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
    new URL(base).port === "8061" &&
        process.env.DB_DATABASE ===
            "/tmp/kardorost-phase112-admin-directory-browser.sqlite" &&
        process.env.BROWSER_PHP_BINARY,
    "Owned seven-user phase112 admin-directory fixture only",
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
    readFileSync("/tmp/kardorost-phase112-browser-config.json", "utf8"),
);
const stateCode = String.raw`require 'vendor/autoload.php';$app=require 'bootstrap/app.php';$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();if(config('database.connections.sqlite.database')!=='/tmp/kardorost-phase112-admin-directory-browser.sqlite'||\App\Models\User::count()!==7||\App\Models\User::where('name','like','بررسی فهرست صرفاً آزمایشی %')->count()!==7)throw new RuntimeException('Only owned phase112 fixture');$cfg=json_decode(file_get_contents('/tmp/kardorost-phase112-browser-config.json'),true);$hash=fn($q)=>hash('sha256',json_encode($q->get()->all(),JSON_THROW_ON_ERROR));$ind=[];foreach(array_keys($cfg['independent'])as$t)$ind[$t]=$hash(\Illuminate\Support\Facades\DB::table($t)->orderBy($t==='role_user'?'user_id':'id'));$prefix=[];foreach($cfg['prefix']as$t=>$p)$prefix[$t]=['key'=>$p['key'],'max'=>$p['max'],'hash'=>$hash(\Illuminate\Support\Facades\DB::table($t)->where($p['key'],'<=',$p['max'])->orderBy($p['key']))];echo json_encode(['independent'=>$ind,'prefix'=>$prefix,'courses'=>\App\Models\Course::orderByDesc('id')->get(['id','title','stage','is_published','coach_id'])->all(),'organizations'=>\App\Models\Organization::withCount('members')->orderByDesc('id')->get()->all(),'course_ledger'=>\App\Models\CourseCreationRequest::count(),'org_ledger'=>\App\Models\OrganizationCreationRequest::count()]);`;
function state() {
    return JSON.parse(
        execFileSync(process.env.BROWSER_PHP_BINARY, ["-r", stateCode], {
            encoding: "utf8",
            env: {
                ...process.env,
                DB_CONNECTION: "sqlite",
                SMS_DRIVER: "disabled",
            },
        }),
    );
}
function preserved() {
    const s = state();
    assert.deepEqual(s.independent, config.independent);
    assert.deepEqual(s.prefix, config.prefix);
    return s;
}
async function pageData() {
    return evaluate(
        `(async()=>{const r=await fetch(location.href,{headers:{'X-Inertia':'true','X-Inertia-Version':JSON.parse(document.querySelector('script[data-page]').textContent).version,Accept:'application/json'}});if(!r.ok)throw Error('Directory data '+r.status);return (await r.json()).props})()`,
    );
}
async function checkRows(section, rows) {
    const props = await pageData();
    assert.deepEqual(
        props[section].map((r) => r.id),
        rows.map((r) => r.id),
    );
    assert.equal(
        props[section === "courses" ? "organizations" : "courses"].length,
        0,
    );
    assert.equal(
        await evaluate(
            `document.querySelectorAll('[data-admin-${section === "courses" ? "course" : "organization"}-row]').length`,
        ),
        rows.length,
    );
    return props;
}
async function search(values) {
    for (const [key, value] of Object.entries(values))
        await fill("[name=directory_" + key + "]", String(value));
    await submit("[data-admin-directory-filters]");
    await networkIdle();
    await until(
        `!document.querySelector('[data-admin-directory-filters] button').disabled`,
    );
}
async function clear() {
    await click("[data-clear-directory-filters]");
    await until(`location.search===''`);
}
async function paging(section, rows) {
    await goto("/admin/" + section);
    let p = await checkRows(section, rows.slice(0, 20));
    assert.equal(p.pagination.total, rows.length);
    assert.equal(p.pagination.per_page, 20);
    await click(".finance-pagination a:last-child");
    await until(`new URL(location.href).searchParams.get('page')==='2'`);
    await checkRows(section, rows.slice(20, 40));
    await click(".finance-pagination a:last-child");
    await until(`new URL(location.href).searchParams.get('page')==='3'`);
    await checkRows(section, rows.slice(40, 60));
    await click(".finance-pagination a");
    await until(`new URL(location.href).searchParams.get('page')==='2'`);
    await checkRows(section, rows.slice(20, 40));
}
async function filtersFor(section, rows) {
    await goto("/admin/" + section);
    await search({ q: "50%_!" });
    let p = await checkRows(
        section,
        rows.filter((r) => (r.title ?? r.name).includes("50%_!")),
    );
    assert.equal(p.pagination.total, 1);
    await clear();
    const id = rows.at(-1).id;
    await search({
        id: String(id).replace(/\d/g, (d) => "۰۱۲۳۴۵۶۷۸۹"[Number(d)]),
    });
    await checkRows(
        section,
        rows.filter((r) => r.id === id),
    );
    assert.equal(
        await evaluate(`document.querySelector('[name=directory_id]').value`),
        String(id),
    );
    await clear();
    if (section === "courses") {
        await search({
            stage: 1,
            publication: "published",
            assignment: "assigned",
            coach_id: config.users[1],
        });
        const wanted = rows.filter(
            (r) =>
                r.stage === 1 &&
                r.is_published &&
                r.coach_id === config.users[1],
        );
        p = await checkRows(section, wanted.slice(0, 20));
        assert.equal(p.pagination.total, wanted.length);
        await clear();
        await search({ assignment: "unavailable" });
        const unavailable = rows.filter((r) =>
            [config.users[4], config.users[5]].includes(r.coach_id),
        );
        p = await checkRows(section, unavailable.slice(0, 20));
        assert.equal(p.pagination.total, unavailable.length);
        await clear();
        await goto("/admin/courses?coach_id=" + config.users[5]);
        p = await checkRows(
            section,
            rows.filter((r) => r.coach_id === config.users[5]),
        );
        assert.equal(
            await evaluate(
                `document.querySelector('[name=directory_coach_id] option:checked').textContent.includes('انتخاب قبلی')`,
            ),
            true,
        );
        await clear();
    } else {
        await search({ type: "university", status: "suspended" });
        const wanted = rows.filter(
            (r) => r.type === "university" && r.status === "suspended",
        );
        p = await checkRows(section, wanted);
        assert.equal(p.pagination.total, wanted.length);
        await clear();
        await search({ id: config.organizations[0] });
        p = await pageData();
        assert.equal(p.organizations[0].members_count, 1);
        await clear();
    }
    await search({ q: "هیچ مورد ساختگی با این عبارت وجود ندارد 112" });
    await checkRows(section, []);
    assert(
        await evaluate(
            `document.body.innerText.includes('با این شرایط پیدا نشد')`,
        ),
    );
    await clear();
    await goto("/admin/" + section + "?page=9999");
    p = await checkRows(section, []);
    assert.equal(p.pagination.total, rows.length);
    assert(
        await evaluate(
            `document.querySelector('[data-directory-count]').textContent.includes('این صفحه خالی است')`,
        ),
    );
    await click('a.text-link[href*="page=1"]');
    await until(`new URL(location.href).searchParams.get('page')==='1'`);
    await checkRows(section, rows.slice(0, 20));
    await responsive();
    await screenshot(
        "/tmp/kardorost-phase112-" + section + "-mobile.png",
        false,
        "[data-admin-directory-filters]",
    );
}
const checkpoint = "/tmp/kardorost-phase112-browser-progress.json";
let progress;
try {
    progress = JSON.parse(readFileSync(checkpoint, "utf8"));
} catch (error) {
    if (error.code !== "ENOENT") throw error;
    progress = {};
}
const completedAtStart = !!progress.complete;
async function saveProgress() {
    lease();
    await writeFile(checkpoint, JSON.stringify(progress), { mode: 0o600 });
}
async function createWithDraft(section) {
    const isCourse = section === "courses",
        form = isCourse ? "[data-course-create]" : "[data-organization-create]";
    const prefix = isCourse ? "course_create_" : "organization_create_";
    const title =
        (isCourse ? "دوره" : "سازمان") +
        " تازه از صفحه فیلترشده صرفاً آزمایشی۱۱۲";
    const before = preserved();
    const existing = (isCourse ? before.courses : before.organizations).filter(
        (r) => (r.title ?? r.name) === title,
    );
    if (existing.length) {
        assert.equal(existing.length, 1);
        assert(
            progress[section]?.request_key,
            "Only resume an explicitly saved owned request",
        );
        progress[section].complete = true;
        await saveProgress();
        return;
    }
    assert.equal(isCourse ? before.course_ledger : before.org_ledger, 0);
    await goto("/admin/" + section);
    await click(".page-intro button");
    await until("!!document.querySelector(" + JSON.stringify(form) + ")");
    const key = await evaluate(
        `document.querySelector('${form} [name=request_key]').value`,
    );
    for (const [field, value] of Object.entries(
        isCourse
            ? {
                  title,
                  description:
                      "تنها بررسی نرم‌افزار؛ بدون آموزش، وجه یا اعتبار واقعی.",
                  price: "0",
                  capacity: "3",
                  format: "recorded",
              }
            : { name: title, type: "company", phone: "09121234563" },
    ))
        await fill("[name=" + prefix + field + "]", value);
    await click("[name=" + prefix + "reviewed]");
    function draft() {
        return evaluate(
            `(()=>{const f=document.querySelector('${form}');return f?{key:f.querySelector('[name=request_key]').value,title:f.querySelector('[name=${prefix}${isCourse ? "title" : "name"}]').value,reviewed:f.querySelector('[name=${prefix}reviewed]').checked}:null})()`,
        );
    }
    const expected = await draft();
    assert(expected.reviewed);
    await search({ q: "فهرست صرفاً آزمایشی۱۱۲" });
    assert.deepEqual(await draft(), expected);
    await click(".finance-pagination a:last-child");
    await until(`new URL(location.href).searchParams.get('page')==='2'`);
    assert.deepEqual(await draft(), expected);
    await responsive();
    await screenshot(
        "/tmp/kardorost-phase112-" + section + "-draft-mobile.png",
        false,
        form,
    );
    progress[section] = { request_key: key, title, complete: false };
    await saveProgress();
    await submit(form);
    await until(`!document.querySelector('${form}') && location.search===''`);
    await networkIdle();
    const after = preserved();
    assert.equal(isCourse ? after.course_ledger : after.org_ledger, 1);
    assert.equal(
        (isCourse ? after.courses : after.organizations)[0][
            isCourse ? "title" : "name"
        ],
        title,
    );
    await checkRows(
        section,
        (isCourse ? after.courses : after.organizations).slice(0, 20),
    );
    await click(".page-intro button");
    await until("!!document.querySelector(" + JSON.stringify(form) + ")");
    assert.notEqual((await draft()).key, key);
    assert.equal((await draft()).title, "");
    assert.equal((await draft()).reviewed, false);
    await click(".page-intro button");
    progress[section].complete = true;
    await saveProgress();
}
try {
    let current = preserved();
    assert(
        [41, 42].includes(current.courses.length) &&
            [41, 42].includes(current.organizations.length),
    );
    const initial = current;
    await login("admin");
    for (const section of ["courses", "organizations"]) {
        await paging(section, current[section]);
        await filtersFor(section, current[section]);
        assert.deepEqual(preserved(), initial);
    }
    if (!progress.complete) {
        await createWithDraft("courses");
        await createWithDraft("organizations");
        progress.complete = true;
        await saveProgress();
    }
    current = preserved();
    assert.equal(current.courses.length, 42);
    assert.equal(current.organizations.length, 42);
    assert.equal(current.course_ledger, 1);
    assert.equal(current.org_ledger, 1);
    const frozen = current;
    for (const role of ["student", "coach", "organization"]) {
        await login(
            role,
            role === "organization"
                ? process.env.BROWSER_ORG_ADMIN_PHONE
                : undefined,
        );
        for (const section of ["courses", "organizations"])
            assert.equal(await status("/admin/" + section), 403);
        if (role === "student")
            assert.equal(
                await status("/learning/" + config.enrollment_id),
                200,
            );
    }
    assert.deepEqual(preserved(), frozen);
    await login("admin");
    await goto("/admin/courses");
    await checkRows("courses", frozen.courses.slice(0, 20));
    await responsive();
    await screenshot(
        "/tmp/kardorost-phase112-final-courses-mobile.png",
        false,
        "[data-admin-directory-filters]",
    );
    await goto("/admin/organizations");
    await checkRows("organizations", frozen.organizations.slice(0, 20));
    await responsive();
    await screenshot(
        "/tmp/kardorost-phase112-final-organizations-mobile.png",
        false,
        "[data-admin-directory-filters]",
    );
    assert.deepEqual(preserved(), frozen);
    assert.equal(externalRequests.length, 0);
    assert.deepEqual(exceptions, []);
    console.log(
        JSON.stringify({
            result: "passed",
            completed_readonly: completedAtStart,
            courses: 42,
            organizations: 42,
            pages: [20, 20, 2],
            literal_search_filters_persian_ids_empty_and_out_of_range: true,
            reviewed_drafts_preserved_across_filter_and_paging: true,
            successful_creation_returns_to_unfiltered_first_page_with_fresh_UUID: true,
            independent_hashes: Object.keys(config.independent).length,
            old_prefix_hashes: Object.keys(config.prefix).length,
            roles_GET_403: 3,
            external_requests: 0,
            viewports: [320, 390, 768, 1440],
            actual_funds_or_official_credentials: false,
        }),
    );
} finally {
    await send("Page.close");
    socket.close();
}
