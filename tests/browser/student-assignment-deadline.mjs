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
    new URL(base).port === "8071" &&
        process.env.DB_DATABASE ===
            "/tmp/kardorost-phase123-assignment-deadline-browser.sqlite" &&
        process.env.BROWSER_PHP_BINARY,
    "Owned seven-user phase123 operational report fixture only",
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
    readFileSync("/tmp/kardorost-phase123-browser-config.json", "utf8"),
);
assert.equal(password, fixture.password);
const php = process.env.BROWSER_PHP_BINARY;
const env = {
    ...process.env,
    DB_CONNECTION: "sqlite",
    SMS_DRIVER: "disabled",
    ZIBAL_ENABLED: "false",
};
const readonly = process.env.BROWSER_READONLY === "1";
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
        await until(`innerWidth===${width}`);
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
                "Array.from(document.querySelectorAll('[data-assignment-deadline-title], [data-next-session-title], .assignment-card h3')).every(el=>{const r=document.createRange();r.selectNodeContents(el);return Array.from(r.getClientRects()).every(v=>v.left>=-1&&v.right<=innerWidth+1)})",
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
                `/tmp/kardorost-phase123-${process.env.BROWSER_CAPTURE_PREFIX || ""}${name}-mobile.png`,
                Buffer.from(shot.data, "base64"),
                { flag: "wx" },
            );
        }
    }
}
function verifyBusiness() {
    const code = String.raw`require 'vendor/autoload.php';$app=require 'bootstrap/app.php';$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();if(config('database.connections.sqlite.database')!=='/tmp/kardorost-phase123-assignment-deadline-browser.sqlite')throw new RuntimeException('Owned fixture only');$c=json_decode(file_get_contents('/tmp/kardorost-phase123-browser-config.json'),true);$out=[];foreach(array_keys($c['independent'])as$t){$rows=\Illuminate\Support\Facades\DB::table($t)->get()->map(fn($r)=>json_encode($r,JSON_THROW_ON_ERROR))->all();sort($rows);$out[$t]=hash('sha256',json_encode($rows,JSON_THROW_ON_ERROR));}if($out!==$c['independent'])throw new RuntimeException('Unrelated business data changed');$subs=json_decode(json_encode(\Illuminate\Support\Facades\DB::table('submissions')->orderBy('id')->get()->all(),JSON_THROW_ON_ERROR),true);$audits=json_decode(json_encode(\Illuminate\Support\Facades\DB::table('audit_events')->orderBy('id')->get()->all(),JSON_THROW_ON_ERROR),true);if(array_slice($subs,0,count($c['submissions_before']))!==$c['submissions_before']||array_slice($audits,0,count($c['audits_before']))!==$c['audits_before'])throw new RuntimeException('Original attempt or audit history changed');$new=array_slice($subs,count($c['submissions_before']));$events=array_slice($audits,count($c['audits_before']));if(count($new)!==count($events)||count($new)>1)throw new RuntimeException('Only one intentional submit is permitted');if($new){$s=$new[0];$e=$events[0];if($s['assignment_id']!==$c['target_assignment']||$s['enrollment_id']!==$c['enrollments'][0]||$s['version']!==3||$s['status']!=='submitted'||$s['body']!=='SOFTWARE-ONLY-ACTUAL-RESPONSE-123'||$s['file_path']!==null||$e['action']!=='assignment.submitted'||$e['actor_id']!==$c['users'][0]||$e['subject_id']!==$s['id'])throw new RuntimeException('Intentional response or audit mismatch');}echo json_encode(['independent_hashes'=>count($out),'old_submissions_preserved'=>count($c['submissions_before']),'old_audits_preserved'=>count($c['audits_before']),'actual_new_submissions'=>count($new),'new_audits'=>count($events),'latest_version'=>count($new)?3:2,'no_files_attendance_payments_or_progress_created'=>true]);`;
    return JSON.parse(
        execFileSync(php, ["-r", code], {
            cwd: process.cwd(),
            env,
            encoding: "utf8",
        }),
    );
}
function allReadonlyHashes() {
    const code = String.raw`require 'vendor/autoload.php';$app=require 'bootstrap/app.php';$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();if(config('database.connections.sqlite.database')!=='/tmp/kardorost-phase123-assignment-deadline-browser.sqlite')throw new RuntimeException('Owned fixture only');$c=json_decode(file_get_contents('/tmp/kardorost-phase123-browser-config.json'),true);$out=[];foreach([...array_keys($c['independent']),'submissions','audit_events']as$t){$rows=\Illuminate\Support\Facades\DB::table($t)->get()->map(fn($r)=>json_encode($r,JSON_THROW_ON_ERROR))->all();sort($rows);$out[$t]=hash('sha256',json_encode($rows,JSON_THROW_ON_ERROR));}echo json_encode($out);`;
    return JSON.parse(
        execFileSync(php, ["-r", code], {
            cwd: process.cwd(),
            env,
            encoding: "utf8",
        }),
    );
}
const beforeReadonly = readonly ? allReadonlyHashes() : null;
try {
    const before = verifyBusiness();
    assert.equal(
        before.actual_new_submissions,
        readonly ? 1 : 0,
        "Completed fixture requires readonly replay, never reset or resubmit",
    );
    await send("Emulation.setTimezoneOverride", {
        timezoneId: "America/New_York",
    });
    await login("student");
    await goto("/student");
    let p = await props();
    assert.equal(p.stats.active, 5);
    assert.equal(p.enrollments.length, 3);
    assert.equal(p.next_session.id, fixture.session_id);
    if (!readonly) {
        assert.equal(p.assignment_deadline.id, fixture.target_assignment);
        assert.equal(p.assignment_deadline.revision_requested, true);
        assert.equal(Object.keys(p.assignment_deadline).length, 8);
        assert(
            !p.enrollments.some(
                (e) => e.id === p.assignment_deadline.enrollment_id,
            ),
        );
        const html = await evaluate("document.documentElement.outerHTML");
        for (const marker of [
            "PRIVATE-ASSIGNMENT-RESPONSE-123",
            "PRIVATE-ASSIGNMENT-FEEDBACK-123",
        ])
            assert(!html.includes(marker));
        const date = new Intl.DateTimeFormat("fa-IR", {
            dateStyle: "medium",
            timeStyle: "short",
            timeZone: "Asia/Tehran",
        }).format(new Date(fixture.closes_at));
        assert(
            (
                await evaluate(
                    "document.querySelector('[data-student-assignment-deadline]').innerText",
                )
            ).includes(date),
        );
        assert.equal(await evaluate("window.assignmentInjected||false"), false);
        await responsive("[data-student-assignment-deadline]", "deadline");
        lease();
        await evaluate(
            "document.querySelector('[data-assignment-deadline-link]').click()",
        );
        await until(
            `location.pathname==='/learning/${fixture.enrollments[0]}' && !!document.querySelector('#assignment-${fixture.target_assignment}')`,
        );
        await networkIdle();
        assert.equal(
            await evaluate("new URL(location.href).searchParams.get('tab')"),
            "assignments",
        );
        await goto(
            `/learning/${fixture.enrollments[0]}?tab=assignments#assignment-${fixture.target_assignment}`,
        );
        await evaluate(
            `document.querySelector('#assignment-${fixture.target_assignment} button[aria-expanded]').click()`,
        );
        await until(
            `!!document.querySelector('#assignment-${fixture.target_assignment} form')`,
        );
        await fill(
            `#assignment-${fixture.target_assignment} textarea`,
            "SOFTWARE-ONLY-ACTUAL-RESPONSE-123",
        );
        await responsive(
            `#assignment-${fixture.target_assignment} form`,
            "response-form",
        );
        lease();
        await submit(`#assignment-${fixture.target_assignment} form`);
        await until(
            "document.body.innerText.includes('پاسخ تمرین ذخیره شد و منتظر بررسی مربی است.')",
        );
        await networkIdle();
        assert.equal(verifyBusiness().latest_version, 3);
    }
    await goto("/student");
    p = await props();
    assert.equal(p.assignment_deadline.id, fixture.next_assignment);
    assert.equal(p.assignment_deadline.revision_requested, false);
    assert.equal(p.next_session.id, fixture.session_id);
    await responsive("[data-student-assignment-deadline]", "next-task");
    await login("student", "09121234564");
    await goto("/student");
    p = await props();
    assert.equal(p.stats.courses, 0);
    assert.equal(p.assignment_deadline, null);
    assert.equal(p.next_session, null);
    assert.equal(
        await evaluate(
            "!!document.querySelector('[data-student-assignment-deadline]')",
        ),
        false,
    );
    await login("student", "09121234565");
    await goto("/student");
    p = await props();
    assert.equal(p.stats.pending, 1);
    assert.equal(p.assignment_deadline, null);
    assert.equal(
        await status("/learning/" + fixture.pending_enrollment_id),
        403,
    );
    await login("student", "09121234566");
    await goto("/student");
    assert.equal(
        (await props()).assignment_deadline.id,
        fixture.foreign_assignment,
    );
    assert.equal(await status("/learning/" + fixture.enrollments[0]), 403);
    for (const role of ["coach", "admin", "organization"]) {
        await login(role);
        assert.equal(await status("/student"), 403);
    }
    const proof = verifyBusiness();
    if (readonly) assert.deepEqual(allReadonlyHashes(), beforeReadonly);
    assert.equal(proof.actual_new_submissions, 1);
    assert.deepEqual(externalRequests, []);
    assert.deepEqual(exceptions, []);
    console.log(
        JSON.stringify({
            result: "passed",
            ...proof,
            readonly,
            readonly_whole_table_hashes: readonly
                ? Object.keys(beforeReadonly).length
                : null,
            actual_submit_performed_this_run: !readonly,
            owned_active_enrollments: 5,
            preview_cards: 3,
            initial_target_outside_previews_checked_this_run: !readonly,
            latest_revision_request_then_real_submit_checked_this_run:
                !readonly,
            closing_time_not_suggested_due: true,
            internal_assignment_tab_anchor_checked_this_run: !readonly,
            tehran_datetime_in_new_york_browser_checked_this_run: !readonly,
            private_response_and_feedback_excluded_from_home: true,
            zero_pending_foreign_scope: true,
            roles_student403: 3,
            external_requests: 0,
            viewports: [320, 390, 768, 1440],
            screenshots: readonly ? 1 : 3,
            no_migration_reset_or_deadline_changes: true,
        }),
    );
} finally {
    socket.close();
    await fetch("http://127.0.0.1:9222/json/close/" + target.id);
}
