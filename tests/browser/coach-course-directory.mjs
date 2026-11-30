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
    new URL(base).port === "8064" &&
        process.env.DB_DATABASE ===
            "/tmp/kardorost-phase115-coach-directory-browser.sqlite" &&
        process.env.BROWSER_PHP_BINARY,
    "Owned seven-user phase115 coach course fixture only",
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
    readFileSync("/tmp/kardorost-phase115-browser-config.json", "utf8"),
);
const code = String.raw`require 'vendor/autoload.php';$app=require 'bootstrap/app.php';$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();if(config('database.connections.sqlite.database')!=='/tmp/kardorost-phase115-coach-directory-browser.sqlite'||\App\Models\User::count()!==7||\App\Models\User::where('name','like','بررسی فهرست مربی صرفاً آزمایشی %')->count()!==7)throw new RuntimeException('Only owned phase115 fixture');$cfg=json_decode(file_get_contents('/tmp/kardorost-phase115-browser-config.json'),true);$ind=[];foreach(array_keys($cfg['independent'])as$t)$ind[$t]=hash('sha256',json_encode(\Illuminate\Support\Facades\DB::table($t)->orderBy($t==='role_user'?'user_id':'id')->get()->all(),JSON_THROW_ON_ERROR));$rows=fn($id)=>\App\Models\Course::where('coach_id',$id)->orderByDesc('id')->get(['id','title','stage','is_published'])->toArray();echo json_encode(['hashes'=>$ind,'rows'=>$rows($cfg['users'][1]),'other'=>$rows($cfg['users'][4])]);`;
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
        `(async()=>{const r=await fetch(location.href,{headers:{'X-Inertia':'true','X-Inertia-Version':JSON.parse(document.querySelector('script[data-page]').textContent).version,Accept:'application/json'}});if(!r.ok)throw Error('Coach data '+r.status);return (await r.json()).props})()`,
    );
}
async function checkRows(rows, total = rows.length, assigned = 45) {
    const p = await pageData();
    assert.deepEqual(p.courses, rows);
    assert.equal(p.pagination.total, total);
    assert.equal(p.pagination.per_page, 20);
    assert.equal(p.stats.courses, assigned);
    assert.deepEqual(p.enrollments, []);
    assert(
        p.courses.every(
            (c) =>
                Object.keys(c).sort().join(",") ===
                "id,is_published,stage,title",
        ),
    );
    assert.deepEqual(
        await evaluate(
            `Array.from(document.querySelectorAll('[data-coach-course-row]')).map(e=>Number(e.dataset.coachCourseRow))`,
        ),
        rows.map((c) => c.id),
    );
    assert.equal(
        await evaluate(
            `document.querySelector('[data-coach-assigned-count]').textContent.trim().replace(/\s+/g,' ')`,
        ),
        new Intl.NumberFormat("fa-IR").format(assigned) + " دوره",
    );
    return p;
}
async function search(values) {
    for (const [key, value] of Object.entries(values))
        await fill(
            key === "id"
                ? "[name=coach_id_filter]"
                : "[name=coach_" + key + "]",
            String(value),
        );
    await submit("[data-coach-course-filters]");
    await networkIdle();
    await until(
        `!document.querySelector('[data-coach-course-filters] button').disabled`,
    );
}
async function clear() {
    await click("[data-clear-coach-filters]");
    await until(`location.search===''`);
}
try {
    const before = state(),
        rows = before.rows;
    assert.equal(rows.length, 45);
    await login("coach");
    await checkRows(rows.slice(0, 20), 45);
    await click(".finance-pagination a:last-child");
    await until(`new URL(location.href).searchParams.get('page')==='2'`);
    await checkRows(rows.slice(20, 40), 45);
    await click(".finance-pagination a:last-child");
    await until(`new URL(location.href).searchParams.get('page')==='3'`);
    await checkRows(rows.slice(40), 45);
    await goto("/coach?" + new URLSearchParams({ page: "٢" }));
    let p = await checkRows(rows.slice(20, 40), 45);
    assert.equal(p.pagination.current_page, 2);
    await goto("/coach");
    await search({ q: "50%_!" });
    await checkRows(rows.filter((c) => c.title.includes("50%_!")));
    await clear();
    await search({ stage: "2", publication: "draft" });
    const chosen = rows.filter((c) => c.stage === 2 && !c.is_published);
    await checkRows(chosen);
    await responsive();
    await screenshot(
        "/tmp/kardorost-phase115-coach-filtered-mobile.png",
        false,
        "[data-coach-course-filters]",
    );
    await clear();
    const first = String(config.owned[0]);
    await search({ id: first.replace(/\d/g, (d) => "۰۱۲۳۴۵۶۷۸۹"[Number(d)]) });
    await checkRows(rows.filter((c) => c.id === Number(first)));
    assert.equal(
        await evaluate(
            `document.querySelector('[name=coach_id_filter]').value`,
        ),
        first,
    );
    await clear();
    await goto(
        "/coach?" +
            new URLSearchParams({
                coach_id: String(config.users[4]),
                assignment: "unassigned",
            }),
    );
    p = await checkRows(rows.slice(0, 20), 45);
    assert(
        !Object.hasOwn(p.filters, "coach_id") &&
            !Object.hasOwn(p.filters, "assignment"),
    );
    assert(!p.pagination.next_page_url.includes("coach_id="));
    await clear();
    await search({ id: config.foreign[0] });
    await checkRows([]);
    await clear();
    await search({ q: "هیچ دوره‌ای با این عبارت ساختگی پیدا نمی‌شود۱۱۵" });
    await checkRows([]);
    assert(
        await evaluate(
            `document.body.innerText.includes('دوره‌ای با این شرایط پیدا نشد')`,
        ),
    );
    await clear();
    await goto("/coach?page=9999");
    await checkRows([], 45);
    assert(
        await evaluate(
            `document.querySelector('[data-coach-directory-count]').textContent.includes('این صفحه خالی است')`,
        ),
    );
    await click("[data-first-coach-page]");
    await until(`new URL(location.href).searchParams.get('page')==='1'`);
    await checkRows(rows.slice(0, 20), 45);
    await responsive();
    await screenshot(
        "/tmp/kardorost-phase115-coach-directory-mobile.png",
        false,
        "[data-coach-course-filters]",
    );
    await goto("/teaching/" + first);
    assert.equal(await status("/teaching/" + first), 200);
    assert.equal(await status("/teaching/" + config.foreign[0]), 403);
    assert.equal(await status("/teaching/" + config.foreign[2]), 403);
    assert.deepEqual(state(), before);
    await login("coach", "09121234564");
    await checkRows(before.other, before.other.length, 2);
    assert.equal(await status("/teaching/" + config.foreign[0]), 200);
    assert.equal(await status("/teaching/" + first), 403);
    await login("coach", "09121234566");
    await checkRows([], 0, 0);
    assert(
        await evaluate(
            `document.body.innerText.includes('هنوز دوره‌ای به شما اختصاص داده نشده')`,
        ),
    );
    await responsive();
    await screenshot(
        "/tmp/kardorost-phase115-coach-empty-mobile.png",
        false,
        "[data-coach-course-filters]",
    );
    for (const [role, phone] of [
        ["student", "09121234560"],
        ["admin", "09121234562"],
        ["organization", "09121234563"],
    ]) {
        await login(role, phone);
        assert.equal(await status("/coach"), 403);
        if (role === "student")
            assert.equal(
                await status("/learning/" + config.enrollment_id),
                200,
            );
    }
    assert.deepEqual(state(), before);
    assert.equal(externalRequests.length, 0);
    assert.deepEqual(exceptions, []);
    console.log(
        JSON.stringify({
            result: "passed",
            mode: "read_only_coach_directory",
            synthetic_users: 7,
            assigned_courses: 45,
            other_coach_courses: 2,
            unassigned_courses: 1,
            pages: [20, 20, 5],
            minimal_course_fields_and_full_assigned_count: true,
            literal_search_filters_persian_ID_arabic_page_empty_and_out_of_range: true,
            other_coach_and_empty_coach_scopes: true,
            teaching_access_200_and_foreign_or_unassigned403: true,
            student_learning_preserved: true,
            roles_GET_403: 3,
            independent_hashes: 25,
            external_requests: 0,
            viewports: [320, 390, 768, 1440],
            no_business_mutations: true,
            actual_funds_or_official_credentials: false,
        }),
    );
} finally {
    await send("Page.close");
    socket.close();
}
