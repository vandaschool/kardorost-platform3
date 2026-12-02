import { execFileSync } from "node:child_process";
import { readFileSync } from "node:fs";
import assert from "node:assert/strict";
import { writeFile } from "node:fs/promises";
const base = process.env.BROWSER_BASE_URL;
const password = process.env.BROWSER_PASSWORD;
assert(
    base &&
        password &&
        process.env.BROWSER_STUDENT_PHONE &&
        process.env.BROWSER_COACH_PHONE &&
        process.env.BROWSER_ADMIN_PHONE,
    "Supply isolated browser fixture credentials and BROWSER_BASE_URL.",
);
assert(
    ["127.0.0.1", "localhost"].includes(new URL(base).hostname),
    "This workflow only mutates a local fixture.",
);
assert(
    new URL(base).port === "8065" &&
        process.env.DB_DATABASE ===
            "/tmp/kardorost-phase116-member-directory-browser.sqlite" &&
        process.env.BROWSER_PHP_BINARY,
    "Owned fifty-one-user phase116 member fixture only",
);
const target = await (
    await fetch(
        "http://127.0.0.1:9222/json/new?" + encodeURIComponent(base + "/login"),
        { method: "PUT" },
    )
).json();
const socket = new WebSocket(target.webSocketDebuggerUrl);
await new Promise((resolve) =>
    socket.addEventListener("open", resolve, { once: true }),
);
let id = 0;
const pending = new Map();
const exceptions = [];
const activeRequests = new Set();
let loginRetryAfter = 0;
const externalRequests = [];
socket.addEventListener("message", (event) => {
    const m = JSON.parse(event.data);
    if (
        m.method === "Network.requestWillBeSent" &&
        /^https?:/.test(m.params.request.url) &&
        new URL(m.params.request.url).origin !== new URL(base).origin
    )
        externalRequests.push(m.params.request.url);
    if (
        m.method === "Network.responseReceived" &&
        m.params.response.status === 429 &&
        new URL(m.params.response.url).pathname === "/login"
    ) {
        const entry = Object.entries(m.params.response.headers).find(
            ([name]) => name.toLowerCase() === "retry-after",
        );
        const seconds = Number(entry?.[1]);
        if (Number.isInteger(seconds) && seconds > 0 && seconds <= 60)
            loginRetryAfter = seconds;
    }

    if (
        m.method === "Network.requestWillBeSent" &&
        ["XHR", "Fetch"].includes(m.params.type)
    )
        activeRequests.add(m.params.requestId);
    if (["Network.loadingFinished", "Network.loadingFailed"].includes(m.method))
        activeRequests.delete(m.params.requestId);
    if (m.method === "Runtime.consoleAPICalled" && m.params.type === "error")
        exceptions.push(
            "console: " +
                m.params.args
                    .map((a) => a.description || a.value || "")
                    .join(" "),
        );
    if (m.method === "Runtime.exceptionThrown")
        exceptions.push(m.params.exceptionDetails.text);
    if (m.id) {
        const p = pending.get(m.id);
        if (m.error) p.reject(m.error);
        else p.resolve(m.result);
        pending.delete(m.id);
    }
});
function send(method, params = {}) {
    return new Promise((resolve, reject) => {
        const n = ++id;
        pending.set(n, { resolve, reject });
        socket.send(JSON.stringify({ id: n, method, params }));
    });
}
await send("Runtime.enable");
await send("Page.enable");
await send("Network.enable");
async function evaluate(expression) {
    const r = await send("Runtime.evaluate", {
        expression,
        returnByValue: true,
        awaitPromise: true,
    });
    if (r.exceptionDetails) throw new Error(JSON.stringify(r.exceptionDetails));
    return r.result.value;
}
async function until(expression) {
    for (let i = 0; i < 100; i++) {
        if (await evaluate(expression)) return;
        await new Promise((r) => setTimeout(r, 100));
    }
    throw new Error(
        "Timed out: " +
            expression +
            "\n" +
            (await evaluate("document.body.innerText")),
    );
}
async function goto(path) {
    await networkIdle();
    await evaluate("document.documentElement.dataset.qaNavigation='previous'");
    await send("Page.navigate", { url: base + path });
    await until(
        `location.pathname===${JSON.stringify(path.split("?")[0])} && !!document.querySelector('main') && document.documentElement.dataset.qaNavigation!=='previous' && document.readyState==='complete'`,
    );
    await networkIdle();
}

async function fill(selector, value) {
    await evaluate(
        `(()=>{const el=document.querySelector(${JSON.stringify(selector)});if(!el)throw Error('Missing input');el.value=${JSON.stringify(value)};el.dispatchEvent(new Event('input',{bubbles:true}));el.dispatchEvent(new Event('change',{bubbles:true}));})()`,
    );
}
async function submit(selector) {
    lease();
    await evaluate(
        `document.querySelector(${JSON.stringify(selector)}).requestSubmit()`,
    );
}
async function networkIdle() {
    let stable = 0;
    for (let index = 0; index < 100; index++) {
        stable = activeRequests.size === 0 ? stable + 1 : 0;
        if (stable >= 3) return;
        await new Promise((resolve) => setTimeout(resolve, 100));
    }
    throw new Error(
        "Previous navigation did not finish before switching fixture accounts",
    );
}
async function login(
    role,
    phone = process.env["BROWSER_" + role.toUpperCase() + "_PHONE"],
) {
    for (let attempt = 0; attempt < 3; attempt++) {
        await networkIdle();
        await send("Page.navigate", { url: "about:blank" });
        await until("location.href==='about:blank'");
        await send("Network.clearBrowserCookies");
        await send("Page.navigate", { url: base + "/login" });
        await until("!!document.querySelector('input[name=password]')");
        await networkIdle();
        await fill("[name=phone]", phone);
        await fill("[name=password]", password);
        loginRetryAfter = 0;
        await submit("form");
        for (let index = 0; index < 100; index++) {
            if (await evaluate(`location.pathname==='/${role}'`)) return;
            if (loginRetryAfter > 0) break;
            await new Promise((resolve) => setTimeout(resolve, 100));
        }
        assert(
            loginRetryAfter > 0,
            "Fixture login must either finish or return an actual bounded Retry-After.",
        );
        await networkIdle();
        console.log(
            "Honoring actual login Retry-After: " +
                loginRetryAfter +
                " seconds.",
        );
        const deadline = Date.now() + loginRetryAfter * 1000 + 250;
        while (Date.now() < deadline)
            await new Promise((resolve) =>
                setTimeout(resolve, Math.min(20000, deadline - Date.now())),
            );
    }
    throw new Error(
        "Fixture login remained rate limited after three bounded attempts.",
    );
}

function lease() {
    assert(
        process.env.KARDOROST_LEASE_OWNER,
        "Supply the active delivery lease owner.",
    );
    execFileSync(
        "python3",
        [
            "/workspace/work/kardorost-autonomy-lease.py",
            "touch",
            process.env.KARDOROST_LEASE_OWNER,
        ],
        { stdio: "pipe" },
    );
}

async function click(selector) {
    lease();
    await evaluate(
        `document.querySelector(${JSON.stringify(selector)}).click()`,
    );
    await networkIdle();
}
async function status(path) {
    return evaluate(
        `(async()=>{const r=await fetch(${JSON.stringify(path)});await r.arrayBuffer();return r.status})()`,
    );
}
async function responsive() {
    for (const width of [320, 390, 768, 1440]) {
        await send("Emulation.setDeviceMetricsOverride", {
            width,
            height: 900,
            deviceScaleFactor: 1,
            mobile: width < 768,
        });
        await until(`innerWidth===${width}`);
        await evaluate(
            "new Promise(r=>requestAnimationFrame(()=>requestAnimationFrame(r)))",
        );
        assert(
            await evaluate(
                "document.documentElement.scrollWidth<=innerWidth+1",
            ),
            "No overflow " + width,
        );
        assert(
            await evaluate(
                "Array.from(document.querySelectorAll('[data-coach-course-row]')).every(row=>{const title=row.querySelector('.grow');return title&&title.getBoundingClientRect().width>=row.getBoundingClientRect().width*.6})",
            ),
            "Readable coach course titles at " + width,
        );
        assert(
            await evaluate(
                "Array.from(document.querySelectorAll('[data-learning-row]')).every(row=>{const summary=row.querySelector('.enrollment-summary'),title=summary?.querySelector('.grow'),actions=row.querySelector('.enrollment-actions');return summary&&title&&actions&&title.getBoundingClientRect().width>=summary.getBoundingClientRect().width*.6&&(!actions.children.length||actions.getBoundingClientRect().top>=summary.getBoundingClientRect().bottom-1)})",
            ),
            "Readable learning title and actions below summary at " + width,
        );
        assert(
            await evaluate(
                "(()=>{const icon=document.querySelector('.art-label svg'),label=document.querySelector('.art-label');if(!icon||!label)return true;const r=icon.getBoundingClientRect(),l=label.getBoundingClientRect();return r.width>=16&&r.width<=18&&r.height>=16&&r.height<=18&&l.height<50})()",
            ),
            "Welcome label icon stays compact at " + width,
        );
        await evaluate("document.fonts.ready");
        if (
            await evaluate(
                "!!document.querySelector('[data-admin-course-row]')",
            )
        ) {
            assert(
                await evaluate(
                    "Array.from(document.querySelectorAll('[data-admin-course-row]')).every(row=>{const summary=row.querySelector('.admin-course-summary'),title=summary?.querySelector('.grow'),tools=row.querySelector('.admin-course-tools');return title&&tools&&title.getBoundingClientRect().width>=summary.getBoundingClientRect().width*.6&&tools.getBoundingClientRect().top>=summary.getBoundingClientRect().bottom-1&&Array.from(title.childNodes).filter(n=>n.nodeType===3).every(n=>!n.textContent.trim())})",
                ),
                "Readable course title and separate controls at " + width,
            );
        }
        assert(
            await evaluate(
                "(()=>{return Array.from(document.querySelectorAll('.public-heading h1,[data-public-series-card] h2,[data-public-series-item] h3')).every(h=>{const range=document.createRange();range.selectNodeContents(h);return Array.from(range.getClientRects()).every(r=>r.left>=-1&&r.right<=innerWidth+1)})})()",
            ),
            "Heading visible " +
                width +
                ": " +
                JSON.stringify(
                    await evaluate(
                        "(()=>{const h=document.querySelector('.public-heading h1');return h?{rect:h.getBoundingClientRect().toJSON(),font:getComputedStyle(h).fontSize,text:h.textContent,viewport:innerWidth}:null})()",
                    ),
                ),
        );
    }
}
async function screenshot(path, reload = true, focus = "[data-course-create]") {
    await send("Emulation.setDeviceMetricsOverride", {
        width: 390,
        height: 900,
        deviceScaleFactor: 1,
        mobile: true,
    });
    await until("innerWidth===390");
    await send("Emulation.resetPageScaleFactor");
    if (reload) {
        await evaluate(
            "document.documentElement.dataset.qaScreenshot='previous'",
        );
        await send("Page.reload");
        await until(
            "document.readyState==='complete' && !!document.documentElement && !!document.querySelector('main') && document.documentElement.dataset.qaScreenshot!=='previous'",
        );
    }
    await evaluate("document.fonts.ready");
    await evaluate(
        `(()=>{const editor=document.querySelector(${JSON.stringify(focus)});if(editor)editor.scrollIntoView({block:'start'});else window.scrollTo(0,0)})()`,
    );
    await evaluate(
        "new Promise(r=>requestAnimationFrame(()=>requestAnimationFrame(r)))",
    );
    await until(
        "!document.querySelector('.sidebar') || document.querySelector('.sidebar').getBoundingClientRect().left>=innerWidth-1",
    );
    lease();
    await writeFile(
        path,
        Buffer.from(
            (
                await send("Page.captureScreenshot", {
                    format: "png",
                    captureBeyondViewport: false,
                })
            ).data,
            "base64",
        ),
    );
}
const config = JSON.parse(
    readFileSync("/tmp/kardorost-phase116-browser-config.json", "utf8"),
);
const code = String.raw`require 'vendor/autoload.php';$app=require 'bootstrap/app.php';$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();if(config('database.connections.sqlite.database')!=='/tmp/kardorost-phase116-member-directory-browser.sqlite'||\App\Models\User::count()!==51||\App\Models\User::where('name','like','بررسی اعضای سازمان صرفاً آزمایشی %')->count()!==51)throw new RuntimeException('Only owned phase116 fixture');$cfg=json_decode(file_get_contents('/tmp/kardorost-phase116-browser-config.json'),true);$ind=[];foreach(array_keys($cfg['independent'])as$t){$q=\Illuminate\Support\Facades\DB::table($t);if($t==='role_user')$q->orderBy('user_id')->orderBy('role_id');elseif($t==='organization_user')$q->orderBy('organization_id')->orderBy('user_id');else$q->orderBy('id');$ind[$t]=hash('sha256',json_encode($q->get()->all(),JSON_THROW_ON_ERROR));}$members=fn($id)=>\App\Models\Organization::findOrFail($id)->members()->orderByDesc('users.id')->get(['users.id','name','phone','is_active'])->toArray();echo json_encode(['hashes'=>$ind,'a'=>$members($cfg['organizations'][0]),'b'=>$members($cfg['organizations'][1])]);`;
function state() {
    const s = JSON.parse(
        execFileSync(process.env.BROWSER_PHP_BINARY, ["-r", code], {
            encoding: "utf8",
            env: {
                ...process.env,
                DB_CONNECTION: "sqlite",
                SMS_DRIVER: "disabled",
            },
        }),
    );
    assert.deepEqual(s.hashes, config.independent);
    return s;
}
async function pageData() {
    return evaluate(
        `(async()=>{const r=await fetch(location.href,{headers:{'X-Inertia':'true','X-Inertia-Version':JSON.parse(document.querySelector('script[data-page]').textContent).version,Accept:'application/json'}});if(!r.ok)throw Error('Member data '+r.status);return (await r.json()).props})()`,
    );
}
async function checkRows(
    rows,
    total = rows.length,
    memberCount = 46,
    org = config.organizations[0],
) {
    const p = await pageData();
    assert.equal(p.organization?.id, org);
    assert.deepEqual(p.members, rows);
    assert.equal(p.memberCount, memberCount);
    assert.equal(p.pagination.total, total);
    assert.equal(p.pagination.per_page, 20);
    assert(
        p.members.every(
            (m) =>
                Object.keys(m).sort().join(",") ===
                    "id,is_active,name,phone,pivot" && m.pivot.membership_key,
        ),
    );
    assert.deepEqual(
        await evaluate(
            `Array.from(document.querySelectorAll('[data-member]')).map(e=>Number(e.dataset.member))`,
        ),
        rows.map((m) => m.id),
    );
    assert.equal(
        await evaluate(
            `document.querySelector('[data-organization-member-total]').textContent.trim()`,
        ),
        new Intl.NumberFormat("fa-IR").format(memberCount),
    );
    return p;
}
async function search(values) {
    for (const [key, value] of Object.entries(values))
        await fill(
            key === "id"
                ? "[name=member_id_filter]"
                : "[name=member_" + key + "]",
            String(value),
        );
    await submit("[data-organization-member-filters]");
    await networkIdle();
    await until(
        `!document.querySelector('[data-organization-member-filters] button').disabled`,
    );
}
async function clear() {
    await click("[data-clear-member-filters]");
    await until(`location.search===''`);
}
async function chooseOrganization(id) {
    lease();
    await fill('[aria-label="انتخاب سازمان"]', String(id));
    await networkIdle();
    await until(
        `location.pathname==='/organization'&&location.search===''&&document.querySelector('[aria-label="انتخاب سازمان"]').value===${JSON.stringify(String(id))}`,
    );
}
const row = '[data-member="' + config.users[0] + '"]';
try {
    const before = state(),
        rows = before.a;
    assert.equal(rows.length, 46);
    await login("organization", process.env.BROWSER_ORGANIZATION_PHONE);
    await checkRows(rows.slice(0, 20), 46);
    assert(
        await evaluate(
            `document.body.innerText.includes('سازمان معلق صرفاً آزمایشی۱۱۶')&&!document.body.innerText.includes('سازمان خارج از مدیریت صرفاً آزمایشی۱۱۶')`,
        ),
    );
    await click(".finance-pagination a:last-child");
    await until(`new URL(location.href).searchParams.get('page')==='2'`);
    await checkRows(rows.slice(20, 40), 46);
    await click(".finance-pagination a:last-child");
    await until(`new URL(location.href).searchParams.get('page')==='3'`);
    await checkRows(rows.slice(40), 46);
    await goto("/organization?" + new URLSearchParams({ page: "٢" }));
    let p = await checkRows(rows.slice(20, 40), 46);
    assert.equal(p.pagination.current_page, 2);
    await goto("/organization");
    const target = rows.find((m) => m.id === config.users[0]);
    for (const q of [
        "50%_!",
        "o'reilly",
        "all",
        "۰۹۱۲۱۲۳۴۵۶۰",
        "٠٩١٢١٢٣٤٥٦٠",
        "۵۶۰",
    ]) {
        await search({ q });
        await checkRows([target]);
        await clear();
    }
    await search({ kind: "member", activity: "inactive" });
    await checkRows(
        rows.filter((m) => m.pivot.kind === "member" && !m.is_active),
    );
    await responsive();
    await screenshot(
        "/tmp/kardorost-phase116-inactive-members-mobile.png",
        false,
        "[data-organization-member-filters]",
    );
    await clear();
    await search({ kind: "manager" });
    await checkRows(rows.filter((m) => m.pivot.kind === "manager"));
    assert(await evaluate(`!document.querySelector('[data-member] details')`));
    await clear();
    const first = String(target.id);
    await search({ id: first.replace(/\d/g, (d) => "۰۱۲۳۴۵۶۷۸۹"[Number(d)]) });
    await checkRows([target]);
    assert.equal(
        await evaluate(
            `document.querySelector('[name=member_id_filter]').value`,
        ),
        first,
    );
    await click(row + " details summary");
    await fill(
        row + " textarea[name=reason]",
        "متن صرفاً آزمایشی و ارسال‌نشده۱۱۶",
    );
    const draft = await evaluate(
        `document.querySelector(${JSON.stringify(row + " textarea[name=reason]")}).value`,
    );
    await search({ id: "", q: "50%_!" });
    await checkRows([target]);
    assert.equal(
        await evaluate(
            `document.querySelector(${JSON.stringify(row + " textarea[name=reason]")}).value`,
        ),
        draft,
    );
    assert(
        await evaluate(
            `document.querySelector(${JSON.stringify(row + " details")}).open`,
        ),
    );
    await chooseOrganization(config.organizations[1]);
    p = await checkRows(before.b, 4, 4, config.organizations[1]);
    assert.equal(p.filters.q, "");
    assert.equal(p.pagination.current_page, 1);
    const otherKey = p.members.find((m) => m.id === target.id).pivot
        .membership_key;
    assert.notEqual(otherKey, target.pivot.membership_key);
    assert(
        !(await evaluate(
            `document.querySelector(${JSON.stringify(row + " details")}).open`,
        )),
    );
    await click(row + " details summary");
    assert.equal(
        await evaluate(
            `document.querySelector(${JSON.stringify(row + " textarea[name=reason]")}).value`,
        ),
        "",
    );
    await chooseOrganization(config.organizations[0]);
    await checkRows(rows.slice(0, 20), 46);
    await search({ q: "عضوی با این عبارت ساختگی وجود ندارد۱۱۶" });
    await checkRows([]);
    assert(
        await evaluate(
            `document.body.innerText.includes('عضوی با این شرایط پیدا نشد')`,
        ),
    );
    await clear();
    await search({ id: config.users[4] });
    await checkRows([]);
    await clear();
    await goto(
        "/organization?" +
            new URLSearchParams({
                organization_id: String(config.organizations[3]),
            }),
    );
    await checkRows(rows.slice(0, 20), 46);
    await clear();
    await goto("/organization?page=9999");
    await checkRows([], 46);
    assert(
        await evaluate(
            `document.querySelector('[data-member-directory-count]').textContent.includes('این صفحه خالی است')`,
        ),
    );
    await click("[data-first-member-page]");
    await until(`new URL(location.href).searchParams.get('page')==='1'`);
    await checkRows(rows.slice(0, 20), 46);
    await responsive();
    await screenshot(
        "/tmp/kardorost-phase116-members-mobile.png",
        false,
        "[data-organization-member-filters]",
    );
    assert.deepEqual(state(), before);
    await login("organization", "09121234565");
    await checkRows(before.b, 4, 4, config.organizations[1]);
    assert.deepEqual(
        (await pageData()).organizations.map((o) => o.id).sort((a, b) => a - b),
        [config.organizations[1], config.organizations[3]],
    );
    await login("organization", "09121234566");
    p = await pageData();
    assert.equal(p.organization, null);
    assert.deepEqual(p.members, []);
    assert.equal(p.memberCount, 0);
    assert.equal(p.pagination.total, 0);
    await responsive();
    await screenshot(
        "/tmp/kardorost-phase116-no-organization-mobile.png",
        false,
        ".page-intro",
    );
    for (const [role, phone] of [
        ["student", "09121234560"],
        ["coach", "09121234561"],
        ["admin", "09121234562"],
    ]) {
        await login(role, phone);
        assert.equal(await status("/organization"), 403);
        if (role === "student")
            for (const id of config.enrollments)
                assert.equal(await status("/learning/" + id), 200);
    }
    assert.deepEqual(state(), before);
    assert.equal(externalRequests.length, 0);
    assert.deepEqual(exceptions, []);
    console.log(
        JSON.stringify({
            result: "passed",
            mode: "member_directory_only_session_switches_and_unsent_form",
            synthetic_users: 51,
            main_members: 46,
            second_members: 4,
            pages: [20, 20, 6],
            literal_name_full_mobile_Persian_Arabic_and_partial_phone_search: true,
            kind_account_activity_ID_and_out_of_range_filters: true,
            total_member_count_independent_of_filter: true,
            unchanged_generation_draft_preserved_on_filter: true,
            organization_switch_clears_filters_and_old_generation_form: true,
            other_manager_no_organization_and_foreign_member_scopes: true,
            roles_GET_403: 3,
            independent_hashes: 25,
            external_requests: 0,
            viewports: [320, 390, 768, 1440],
            no_domain_business_mutations_or_deadline_reset: true,
            actual_funds_or_official_credentials: false,
        }),
    );
} finally {
    await send("Page.close");
    socket.close();
}
