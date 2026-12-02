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
    new URL(base).port === "8070" &&
        process.env.DB_DATABASE ===
            "/tmp/kardorost-phase122-next-session-browser.sqlite" &&
        process.env.BROWSER_PHP_BINARY,
    "Owned seven-user phase122 operational report fixture only",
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

const fixture = JSON.parse(
    readFileSync("/tmp/kardorost-phase122-browser-config.json", "utf8"),
);
assert.equal(password, fixture.password);
const php = process.env.BROWSER_PHP_BINARY;
const env = {
    ...process.env,
    DB_CONNECTION: "sqlite",
    SMS_DRIVER: "disabled",
    ZIBAL_ENABLED: "false",
};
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
        try {
            await until(`innerWidth===${width}`);
        } catch (error) {
            const geometry = await evaluate(
                "({width:innerWidth,scroll:document.documentElement.scrollWidth,rows:Array.from(document.querySelectorAll('[data-student-next-session], [data-student-next-session] .simple-row, [data-next-session-title]')).map(el=>({tag:el.tagName,rect:el.getBoundingClientRect().toJSON(),minWidth:getComputedStyle(el).minWidth,overflowWrap:getComputedStyle(el).overflowWrap}))})",
            );
            lease();
            const shot = await send("Page.captureScreenshot", {
                format: "png",
            });
            await writeFile(
                `/tmp/kardorost-phase122-${process.env.BROWSER_CAPTURE_PREFIX || "initial-"}${name}-width-failure.png`,
                Buffer.from(shot.data, "base64"),
                { flag: "wx" },
            );
            throw new Error(JSON.stringify(geometry), { cause: error });
        }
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
                "Array.from(document.querySelectorAll('[data-next-session-title], .live-session-card h3')).every(el=>{const range=document.createRange();range.selectNodeContents(el);return Array.from(range.getClientRects()).every(r=>r.left>=-1&&r.right<=innerWidth+1)})",
            ),
            "Readable next-class title " + width,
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
                `/tmp/kardorost-phase122-${process.env.BROWSER_CAPTURE_PREFIX || ""}${name}-mobile.png`,
                Buffer.from(shot.data, "base64"),
                { flag: "wx" },
            );
        }
    }
}
function verifyBusiness() {
    const code = String.raw`require 'vendor/autoload.php';$app=require 'bootstrap/app.php';$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();if(config('database.connections.sqlite.database')!=='/tmp/kardorost-phase122-next-session-browser.sqlite')throw new RuntimeException('Owned fixture only');$c=json_decode(file_get_contents('/tmp/kardorost-phase122-browser-config.json'),true);$out=[];foreach(array_keys($c['independent'])as$t){$rows=\Illuminate\Support\Facades\DB::table($t)->get()->map(fn($r)=>json_encode($r,JSON_THROW_ON_ERROR))->all();sort($rows);$out[$t]=hash('sha256',json_encode($rows,JSON_THROW_ON_ERROR));}if($out!==$c['independent'])throw new RuntimeException('Business or audit history changed');echo json_encode(['independent_hashes'=>count($out),'attendance_rows'=>\App\Models\Attendance::count(),'payments'=>\App\Models\Payment::count(),'enrollments'=>\App\Models\Enrollment::count()]);`;
    return JSON.parse(
        execFileSync(php, ["-r", code], {
            cwd: process.cwd(),
            env,
            encoding: "utf8",
        }),
    );
}
try {
    verifyBusiness();
    await send("Emulation.setTimezoneOverride", {
        timezoneId: "America/New_York",
    });
    await login("student");
    await goto("/student");
    let p = await props();
    assert.equal(p.stats.active, 5);
    assert.equal(p.enrollments.length, 3);
    assert(!p.enrollments.some((e) => e.id === fixture.enrollments[0]));
    assert.equal(p.next_session.id, fixture.session_id);
    assert.equal(p.next_session.enrollment_id, fixture.enrollments[0]);
    assert.equal(p.next_session.ongoing, false);
    assert.equal(
        p.next_session.url,
        `/learning/${fixture.enrollments[0]}?tab=sessions#live-${fixture.session_id}`,
    );
    assert.equal(Object.keys(p.next_session).length, 10);
    assert.equal(await evaluate("window.nextClassInjected||false"), false);
    assert(
        !(await evaluate("document.documentElement.outerHTML")).includes(
            "PRIVATE-SOFTWARE-MEETING-122",
        ),
    );
    assert(
        !(await evaluate("document.documentElement.outerHTML")).includes(
            "PRIVATE-SOFTWARE-RECORDING-122",
        ),
    );
    const date = new Intl.DateTimeFormat("fa-IR", {
        dateStyle: "medium",
        timeStyle: "short",
        timeZone: "Asia/Tehran",
    }).format(new Date(fixture.starts_at));
    assert(
        (
            await evaluate(
                "document.querySelector('[data-student-next-session]').innerText",
            )
        ).includes(date),
    );
    await responsive("[data-student-next-session]", "next-class");
    lease();
    await evaluate(
        "document.querySelector('[data-next-session-link]').click()",
    );
    await until(
        `location.pathname==='/learning/${fixture.enrollments[0]}' && !!document.querySelector('#live-${fixture.session_id}')`,
    );
    await networkIdle();
    assert.equal(
        await evaluate("new URL(location.href).searchParams.get('tab')"),
        "sessions",
    );
    await goto(
        `/learning/${fixture.enrollments[0]}?tab=sessions#live-${fixture.session_id}`,
    );
    p = await props();
    assert.equal(p.enrollment.id, fixture.enrollments[0]);
    assert(p.sessions.some((s) => s.id === fixture.session_id));
    assert.equal(await evaluate("window.nextClassInjected||false"), false);
    await responsive("#live-" + fixture.session_id, "classroom");
    await login("student", "09121234564");
    await goto("/student");
    p = await props();
    assert.equal(p.stats.courses, 0);
    assert.equal(p.next_session, null);
    assert.equal(
        await evaluate(
            "!!document.querySelector('[data-student-next-session]')",
        ),
        false,
    );
    await responsive(".welcome-card", "empty-home");
    await login("student", "09121234565");
    await goto("/student");
    p = await props();
    assert.equal(p.stats.active, 0);
    assert.equal(p.stats.pending, 1);
    assert.equal(p.next_session, null);
    assert.equal(
        await status("/learning/" + fixture.pending_enrollment_id),
        403,
    );
    await login("student", "09121234566");
    await goto("/student");
    assert.equal((await props()).next_session.id, fixture.foreign_session_id);
    assert.equal(await status("/learning/" + fixture.enrollments[0]), 403);
    for (const role of ["coach", "admin", "organization"]) {
        await login(role);
        assert.equal(await status("/student"), 403);
    }
    const proof = verifyBusiness();
    assert.equal(proof.attendance_rows, 0);
    assert.equal(proof.payments, 0);
    assert.deepEqual(externalRequests, []);
    assert.deepEqual(exceptions, []);
    console.log(
        JSON.stringify({
            result: "passed",
            ...proof,
            owned_active_enrollments: 5,
            preview_cards: 3,
            next_class_outside_previews: true,
            internal_link_opens_sessions_tab: true,
            tehran_datetime_in_new_york_browser: true,
            private_URLs_excluded: true,
            zero_and_pending_only_no_fabricated_class: true,
            foreign_cohort_scoped: true,
            roles_student403: 3,
            external_requests: 0,
            viewports: [320, 390, 768, 1440],
            screenshots: 3,
            actual_live_provider_calls_or_attendance: false,
            no_migration_reset_or_deadline_changes: true,
        }),
    );
} finally {
    socket.close();
    await fetch("http://127.0.0.1:9222/json/close/" + target.id);
}
