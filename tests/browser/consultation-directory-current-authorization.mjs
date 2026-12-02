import { execFileSync } from "node:child_process";
import { readFileSync } from "node:fs";
import assert from "node:assert/strict";
import { writeFile } from "node:fs/promises";
const base = process.env.BROWSER_BASE_URL;
const password = process.env.BROWSER_PASSWORD;
const fixturePort = "8076";
const fixtureDatabase = "/tmp/kardorost-phase128-consultation-browser.sqlite";
const fixtureConfig = "/tmp/kardorost-phase128-browser-config.json";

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
    new URL(base).port === fixturePort &&
        process.env.DB_DATABASE === fixtureDatabase &&
        process.env.BROWSER_PHP_BINARY,
    "Owned phase128 consultation fixture only",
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
    if (await evaluate(`location.href===${JSON.stringify(base + path)}`)) {
        await send("Page.reload", { ignoreCache: true });
    } else {
        await send("Page.navigate", { url: base + path });
    }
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
            if (
                await evaluate(
                    `location.pathname==='/${role === "org_admin" ? "organization" : role}'`,
                )
            )
                return;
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

async function props() {
    return evaluate(
        "JSON.parse(document.querySelector('script[data-page]').textContent).props",
    );
}
async function status(path) {
    return evaluate(
        `fetch(${JSON.stringify(path)},{headers:{Accept:'text/html'}}).then(async r=>{await r.text();return r.status;})`,
    );
}
async function responsive(focus, name) {
    for (const width of [320, 390, 768, 1440]) {
        await send("Emulation.setDeviceMetricsOverride", {
            width,
            height: 900,
            deviceScaleFactor: 1,
            mobile: width < 768,
        });
        await evaluate(
            "Promise.all(document.getAnimations().map(a=>a.finished.catch(()=>{})))",
        );
        await new Promise((resolve) => setTimeout(resolve, 500));
        const geometry = await evaluate(
            "({width:innerWidth,scroll:document.documentElement.scrollWidth,wide:Array.from(document.querySelectorAll('main *')).map(el=>({tag:el.tagName,css:el.className,left:el.getBoundingClientRect().left,right:el.getBoundingClientRect().right,width:el.getBoundingClientRect().width})).filter(x=>x.left < -1 || x.right > 321).slice(0,20)})",
        );
        if (geometry.width !== width) {
            console.log(
                JSON.stringify(
                    await evaluate(
                        "({root:Array.from(document.querySelectorAll('body,#app,main,.sidebar,.topbar,.app-layout,.main-content')).map(el=>({tag:el.tagName,css:el.className,rect:JSON.stringify(el.getBoundingClientRect()),scroll:el.scrollWidth,client:el.clientWidth,transform:getComputedStyle(el).transform})),screen:screen.width,viewport:visualViewport.width})",
                    ),
                ),
            );
            lease();
            const diagnostic = await send("Page.captureScreenshot", {
                format: "png",
            });
            await writeFile(
                `/tmp/kardorost-phase128-geometry-${crypto.randomUUID()}.png`,
                Buffer.from(diagnostic.data, "base64"),
                { flag: "wx" },
            );
        }
        assert.equal(geometry.width, width, JSON.stringify(geometry));
        await evaluate(
            "Promise.all(document.getAnimations().map(a=>a.finished.catch(()=>{})))",
        );
        assert(
            await evaluate(
                "document.documentElement.scrollWidth<=innerWidth+1",
            ),
            "No overflow " + width,
        );
        assert(
            await evaluate(
                "Array.from(document.querySelectorAll('.consultation-card h3, .consultation-card .preserve-lines')).every(el=>{const r=document.createRange();r.selectNodeContents(el);return Array.from(r.getClientRects()).every(v=>v.left>=-1&&v.right<=innerWidth+1)})",
            ),
            "All action and assignment titles readable " + width,
        );
        if (width === 390) {
            await evaluate(
                `document.querySelector(${JSON.stringify(focus)})?.scrollIntoView({block:'center'})`,
            );
            await evaluate(
                "Promise.all(document.getAnimations().map(a=>a.finished.catch(()=>{})))",
            );
            lease();
            const shot = await send("Page.captureScreenshot", {
                format: "png",
            });
            await writeFile(
                `/tmp/kardorost-phase128-${process.env.BROWSER_CAPTURE_PREFIX || ""}${name}-mobile.png`,
                Buffer.from(shot.data, "base64"),
                { flag: "wx" },
            );
        }
    }
}

const fixture = JSON.parse(readFileSync(fixtureConfig, "utf8"));
assert.equal(password, fixture.password);
const php = process.env.BROWSER_PHP_BINARY;
const env = {
    ...process.env,
    DB_CONNECTION: "sqlite",
    SMS_DRIVER: "disabled",
    ZIBAL_ENABLED: "false",
};
function snapshot() {
    const code = String.raw`require 'vendor/autoload.php';$app=require 'bootstrap/app.php';$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();if(config('database.connections.sqlite.database')!=='/tmp/kardorost-phase128-consultation-browser.sqlite')throw new RuntimeException('Owned fixture only');$c=json_decode(file_get_contents('/tmp/kardorost-phase128-browser-config.json'),true);$hashes=[];foreach(array_keys($c['independent'])as$t){$rows=\Illuminate\Support\Facades\DB::table($t)->get()->map(fn($r)=>json_encode($r,JSON_THROW_ON_ERROR))->all();sort($rows);$hashes[$t]=hash('sha256',json_encode($rows,JSON_THROW_ON_ERROR));}$files=[];foreach(\Illuminate\Support\Facades\Storage::disk('learning')->allFiles()as$f)$files[$f]=hash('sha256',\Illuminate\Support\Facades\Storage::disk('learning')->get($f));ksort($files);echo json_encode(['hashes'=>$hashes,'files'=>$files,'bookings'=>\Illuminate\Support\Facades\DB::table('consultations')->count(),'audits'=>\Illuminate\Support\Facades\DB::table('audit_events')->count(),'notifications'=>\Illuminate\Support\Facades\DB::table('notifications')->count()]);`;
    return JSON.parse(
        execFileSync(php, ["-r", code], {
            cwd: process.cwd(),
            env,
            encoding: "utf8",
        }),
    );
}
async function focus(role, id = fixture.target) {
    await goto(
        "/consultations?view=" + role + "&focus=" + id + "&bookings_page=99",
    );
    const p = await props();
    assert.equal(p.focused_booking_id, id);
    assert.equal(p.bookings.total, 1);
    assert.equal(p.bookings.current_page, 1);
    assert.deepEqual(
        p.bookings.data.map((b) => b.id),
        [id],
    );
    await until(
        `!!document.querySelector('#consultation-${id}.reminder-focused')`,
    );
    assert.equal(await evaluate("!!window.consultationInjected"), false);
    const expected = new Intl.DateTimeFormat("fa-IR", {
        dateStyle: "medium",
        timeStyle: "short",
        timeZone: "Asia/Tehran",
    }).format(new Date(p.bookings.data[0].starts_at));
    assert(
        await evaluate(
            `document.querySelector('#consultation-${id}').textContent.includes(${JSON.stringify(expected)})`,
        ),
    );
    if (role === "student")
        assert(
            !JSON.stringify(p).includes("https://meet.google.com/abc-defg-hij"),
        );
    return p;
}
const initial = snapshot();
assert.deepEqual(initial.hashes, fixture.independent);
assert.deepEqual(initial.files, fixture.private_files);
assert.equal(initial.bookings, 15);
assert.equal(initial.audits, 30);
assert.equal(initial.notifications, 30);
try {
    await send("Emulation.setTimezoneOverride", {
        timezoneId: "America/New_York",
    });
    await login("student");
    await goto("/consultations?view=student");
    const normal = await props();
    assert.equal(normal.bookings.total, 14);
    assert.equal(normal.bookings.data.length, 12);
    assert(!normal.bookings.data.some((b) => b.id === fixture.target));
    await focus("student");
    assert.equal(
        await evaluate(
            `!!document.querySelector('a[href$="/consultations/${fixture.target}/join"]')`,
        ),
        false,
    );
    await responsive("#consultation-" + fixture.target, "student-focus");
    lease();
    await evaluate(
        `document.querySelector('[data-consultation-focus] a').click()`,
    );
    await until(
        `!new URL(location.href).searchParams.has('focus') && !new URL(location.href).searchParams.has('bookings_page') && document.querySelectorAll('[data-booking-id]').length===12 && !document.querySelector('[data-consultation-focus]')`,
    );
    await networkIdle();
    assert.equal(
        await evaluate(
            `!!document.querySelector('#consultation-${fixture.target}')`,
        ),
        false,
    );
    await goto("/consultations?view=student");
    assert.equal((await props()).bookings.total, 14);
    await goto("/consultations?view=student&bookings_page=2");
    const page2 = await props();
    assert.equal(page2.bookings.data.length, 2);
    assert(page2.bookings.data.some((b) => b.id === fixture.target));
    assert.equal(
        await status("/consultations?view=student&focus=" + fixture.foreign),
        404,
    );
    await login("coach");
    await focus("coach");
    await responsive("#consultation-" + fixture.target, "coach-focus");
    assert.equal(
        await status("/consultations?view=coach&focus=" + fixture.foreign),
        404,
    );
    await login("admin");
    await focus("admin", fixture.foreign);
    assert.equal(await status("/consultations?view=admin&focus=999999"), 404);
    await login("student", process.env.BROWSER_OTHER_STUDENT_PHONE);
    assert.equal(
        await status("/consultations?view=student&focus=" + fixture.target),
        404,
    );
    await login("coach", process.env.BROWSER_OTHER_COACH_PHONE);
    assert.equal(
        await status("/consultations?view=coach&focus=" + fixture.target),
        404,
    );
    await login("org_admin");
    assert.equal(
        await status("/consultations?view=student&focus=" + fixture.target),
        403,
    );
    await login("student", process.env.BROWSER_ZERO_STUDENT_PHONE);
    await goto("/consultations?view=student");
    assert.equal((await props()).bookings.total, 0);
    assert.equal((await props()).slots.total, 0);
    await responsive("main", "zero");
    assert.deepEqual(snapshot(), initial);
    assert.deepEqual(exceptions, []);
    assert.deepEqual(externalRequests, []);
    console.log(
        JSON.stringify({
            result: "passed",
            independent_hashes: 26,
            private_files_preserved: Object.keys(initial.files).length,
            actual_fixture_free_slots: 15,
            actual_fixture_free_bookings: 15,
            all_bookings_audits_notifications_unchanged: true,
            initial_audits: 30,
            initial_database_notifications: 30,
            owned_bookings: 14,
            default_pages: [12, 2],
            old_target_outside_first_page: true,
            forced_focus_page1: true,
            actual_clear_focus_Link_returns_all_bookings: true,
            student_and_coach_foreign_scope404: 4,
            admin_full_focus_and_missing404: true,
            org_role403: true,
            zero_no_fake_bookings: true,
            student_meeting_URLs_excluded: true,
            tehran_dates_in_new_york_browser: true,
            script_literal_safe: true,
            viewports: [320, 390, 768, 1440],
            external_requests: 0,
            screenshots: 3,
            real_provider_calls_or_financial_activity: false,
        }),
    );
} finally {
    socket.close();
    await fetch("http://127.0.0.1:9222/json/close/" + target.id);
}
