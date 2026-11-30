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
    new URL(base).port === "8062" &&
        process.env.DB_DATABASE ===
            "/tmp/kardorost-phase113-student-home-browser.sqlite" &&
        process.env.BROWSER_PHP_BINARY,
    "Owned seven-user phase113 student home fixture only",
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
    readFileSync("/tmp/kardorost-phase113-browser-config.json", "utf8"),
);
const code = String.raw`require 'vendor/autoload.php';$app=require 'bootstrap/app.php';$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();if(config('database.connections.sqlite.database')!=='/tmp/kardorost-phase113-student-home-browser.sqlite'||\App\Models\User::count()!==7||\App\Models\User::where('name','like','بررسی خانه دانشجو صرفاً آزمایشی %')->count()!==7)throw new RuntimeException('Only owned phase113 fixture');$cfg=json_decode(file_get_contents('/tmp/kardorost-phase113-browser-config.json'),true);$ind=[];foreach(array_keys($cfg['independent'])as$t)$ind[$t]=hash('sha256',json_encode(\Illuminate\Support\Facades\DB::table($t)->orderBy($t==='role_user'?'user_id':'id')->get()->all(),JSON_THROW_ON_ERROR));echo json_encode($ind);`;
function preserved() {
    const hashes = JSON.parse(
        execFileSync(process.env.BROWSER_PHP_BINARY, ["-r", code], {
            encoding: "utf8",
            env: {
                ...process.env,
                DB_CONNECTION: "sqlite",
                SMS_DRIVER: "disabled",
            },
        }),
    );
    assert.deepEqual(hashes, config.independent);
    return hashes;
}
async function pageData() {
    return evaluate(
        `(async()=>{const r=await fetch(location.href,{headers:{'X-Inertia':'true','X-Inertia-Version':JSON.parse(document.querySelector('script[data-page]').textContent).version,Accept:'application/json'}});if(!r.ok)throw Error('Home data '+r.status);return (await r.json()).props})()`,
    );
}
async function checkHome(active, pending, total, ids) {
    const p = await pageData();
    assert.deepEqual(p.stats, { courses: total, active, pending });
    assert.deepEqual(
        p.enrollments.map((e) => e.id),
        ids,
    );
    assert.deepEqual(p.courses, []);
    assert(
        p.enrollments.every(
            (e) =>
                Object.keys(e).sort().join(",") === "cohort,course,id,status" &&
                e.status === "active" &&
                Object.keys(e.course).join(",") === "title" &&
                Object.keys(e.cohort).join(",") === "title",
        ),
    );
    for (const [key, n] of Object.entries({ active, pending, total }))
        assert.equal(
            await evaluate(
                `document.querySelector('[data-student-${key}-count]').textContent.trim()`,
            ),
            new Intl.NumberFormat("fa-IR").format(n),
        );
    assert.deepEqual(
        await evaluate(
            `Array.from(document.querySelectorAll('[data-student-course-preview]')).map(a=>Number(a.dataset.studentCoursePreview))`,
        ),
        ids,
    );
    assert.equal(
        await evaluate(
            `document.querySelector('.welcome-copy a').getAttribute('href')`,
        ),
        active || pending ? "/learning" : "/courses",
    );
    await responsive();
    return p;
}
try {
    const before = preserved();
    await login("student");
    const owner = await checkHome(5, 4, 12, config.preview_ids);
    assert(
        await evaluate(
            `document.querySelector('.welcome-copy h2').textContent.includes('به مسیر یادگیری‌تان برگردید')`,
        ),
    );
    await screenshot(
        "/tmp/kardorost-phase113-owner-home-final-mobile.png",
        false,
        ".stats-grid",
    );
    for (const card of owner.enrollments) {
        await goto("/learning/" + card.id);
        assert.equal(await status("/learning/" + card.id), 200);
        await goto("/student");
        await checkHome(5, 4, 12, config.preview_ids);
    }
    await goto("/learning/" + config.owner_enrollments[0]);
    assert.equal(await status("/learning/" + config.owner_enrollments[0]), 200);
    await goto("/learning");
    assert.equal(await status("/learning"), 200);
    assert.deepEqual(preserved(), before);
    await login("student", "09121234564");
    const peer = await pageData();
    assert.equal(peer.stats.courses, 1);
    assert.equal(peer.stats.active, 1);
    assert.equal(peer.enrollments.length, 1);
    assert(!config.owner_enrollments.includes(peer.enrollments[0].id));
    await checkHome(1, 0, 1, [peer.enrollments[0].id]);
    await login("student", "09121234565");
    await checkHome(0, 2, 2, []);
    assert(
        await evaluate(
            `document.querySelector('.welcome-copy h2').textContent.includes('ثبت‌نامتان را کامل کنید')`,
        ),
    );
    await screenshot(
        "/tmp/kardorost-phase113-pending-home-final-mobile.png",
        false,
        ".welcome-card",
    );
    await login("student", "09121234566");
    await checkHome(0, 0, 0, []);
    assert(
        await evaluate(
            `document.querySelector('.welcome-copy h2').textContent.includes('یک شروع آگاهانه')`,
        ),
    );
    await screenshot(
        "/tmp/kardorost-phase113-zero-home-final-mobile.png",
        false,
        ".welcome-card",
    );
    for (const [role, phone] of [
        ["coach", "09121234561"],
        ["admin", "09121234562"],
        ["organization", "09121234563"],
    ]) {
        await login(role, phone);
        assert.equal(await status("/student"), 403);
    }
    await login("student");
    await checkHome(5, 4, 12, config.preview_ids);
    assert.deepEqual(preserved(), before);
    assert.equal(externalRequests.length, 0);
    assert.deepEqual(exceptions, []);
    console.log(
        JSON.stringify({
            result: "passed",
            mode: "read_only_home_and_learning_navigation",
            synthetic_users: 7,
            owner: { active: 5, pending: 4, total: 12, preview_cards: 3 },
            other_owner_scope: true,
            pending_only_and_zero_homes: true,
            exact_counts_and_minimal_card_fields: true,
            actual_learning_links: 4,
            independent_hashes: 18,
            roles_GET_403: 3,
            external_requests: 0,
            viewports: [320, 390, 768, 1440],
            no_business_mutations_or_deadline_reset: true,
            actual_funds_or_official_credentials: false,
        }),
    );
} finally {
    await send("Page.close");
    socket.close();
}
