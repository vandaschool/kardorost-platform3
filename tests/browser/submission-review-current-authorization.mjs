import { execFileSync } from "node:child_process";
import { readFileSync } from "node:fs";
import assert from "node:assert/strict";
import { writeFile } from "node:fs/promises";
const base = process.env.BROWSER_BASE_URL;
const password = process.env.BROWSER_PASSWORD;
const fixturePort = "8074";
const fixtureDatabase = "/tmp/kardorost-phase125-review-browser.sqlite";
const fixtureConfig = "/tmp/kardorost-phase125-browser-config.json";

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
    "Owned phase125 review fixture only",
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
                `/tmp/kardorost-phase125-geometry-${crypto.randomUUID()}.png`,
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
                "Array.from(document.querySelectorAll('.teaching-assignment strong, .review-card h3, .review-card > .section-heading .caption, .assignment-card h3')).every(el=>{const r=document.createRange();r.selectNodeContents(el);return Array.from(r.getClientRects()).every(v=>v.left>=-1&&v.right<=innerWidth+1)})",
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
                `/tmp/kardorost-phase125-${process.env.BROWSER_CAPTURE_PREFIX || ""}${name}-mobile.png`,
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
const readonly = process.env.BROWSER_READONLY === "1";
const feedback =
    "بازخورد صرفاً آزمایشی۱۲۵ <script>window.reviewInjected=true</script>";
function snapshot() {
    const code = String.raw`require 'vendor/autoload.php';$app=require 'bootstrap/app.php';$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();if(config('database.connections.sqlite.database')!=='/tmp/kardorost-phase125-review-browser.sqlite')throw new RuntimeException('Owned fixture required');$c=json_decode(file_get_contents('/tmp/kardorost-phase125-browser-config.json'),true);$hashes=[];foreach([...array_keys($c['independent']),'submissions','submission_reviews','notifications','audit_events']as$t){$rows=\Illuminate\Support\Facades\DB::table($t)->get()->map(fn($r)=>json_encode($r,JSON_THROW_ON_ERROR))->all();sort($rows);$hashes[$t]=hash('sha256',json_encode($rows,JSON_THROW_ON_ERROR));}$files=[];foreach(\Illuminate\Support\Facades\Storage::disk('learning')->allFiles()as$f)$files[$f]=hash('sha256',\Illuminate\Support\Facades\Storage::disk('learning')->get($f));ksort($files);$sub=\App\Models\Submission::sole()->getAttributes();echo json_encode(['hashes'=>$hashes,'files'=>$files,'submission'=>$sub,'audits'=>\Illuminate\Support\Facades\DB::table('audit_events')->orderBy('id')->get()->all(),'reviews'=>\Illuminate\Support\Facades\DB::table('submission_reviews')->orderBy('id')->get()->all(),'notifications'=>\Illuminate\Support\Facades\DB::table('notifications')->orderBy('id')->get()->all()]);`;
    return JSON.parse(
        execFileSync(php, ["-r", code], {
            cwd: process.cwd(),
            env,
            encoding: "utf8",
        }),
    );
}
function verify() {
    const current = snapshot();
    for (const [table, hash] of Object.entries(fixture.independent))
        assert.equal(current.hashes[table], hash, table);
    assert.deepEqual(current.files, fixture.private_files);
    for (const [key, value] of Object.entries(fixture.original_submission))
        if (
            ![
                "status",
                "score",
                "feedback",
                "reviewed_by",
                "reviewed_at",
                "review_version",
                "updated_at",
            ].includes(key)
        )
            assert.deepEqual(current.submission[key], value, key);
    assert.deepEqual(
        current.audits.slice(0, fixture.audits_before.length),
        fixture.audits_before,
    );
    const graded = current.submission.review_version === 1;
    assert.equal(current.reviews.length, graded ? 1 : 0);
    assert.equal(current.notifications.length, graded ? 1 : 0);
    assert.equal(
        current.audits.length,
        fixture.audits_before.length + (graded ? 1 : 0),
    );
    if (graded) {
        assert.equal(current.submission.status, "reviewed");
        assert.equal(current.submission.score, 0);
        assert.equal(current.submission.reviewed_by, fixture.users[1]);
        assert.equal(current.submission.feedback, feedback);
        assert.equal(current.reviews[0].reviewer_id, fixture.users[1]);
        assert.equal(current.reviews[0].revision, 1);
        assert.equal(current.reviews[0].score, 0);
        assert.equal(current.reviews[0].feedback, feedback);
        assert.equal(current.notifications[0].notifiable_id, fixture.users[0]);
        assert.equal(
            JSON.parse(current.notifications[0].data).submission_id,
            fixture.submission,
        );
        assert.equal(current.notifications[0].read_at, null);
        const audit = current.audits.at(-1);
        assert.equal(audit.action, "assignment.reviewed");
        assert.equal(audit.actor_id, fixture.users[1]);
        assert.equal(audit.subject_id, fixture.submission);
    } else {
        assert.equal(current.submission.status, "submitted");
        assert.equal(current.submission.review_version, 0);
    }
    return current;
}
async function patchReview() {
    lease();
    return evaluate(
        `fetch('/submissions/${fixture.submission}/review',{method:'PATCH',headers:{Accept:'application/json','Content-Type':'application/json','X-XSRF-TOKEN':decodeURIComponent(document.cookie.split('; ').find(x=>x.startsWith('XSRF-TOKEN=')).slice(11))},body:JSON.stringify({status:'reviewed',score:0,feedback:'UNAUTHORIZED-OR-STALE-SOFTWARE-ONLY',expected_review_version:0})}).then(async r=>{await r.text();return r.status;})`,
    );
}
async function teaching() {
    await goto("/teaching/" + fixture.course);
    await evaluate(
        `Array.from(document.querySelectorAll('nav.learning-tabs button')).find(b=>b.textContent.includes('تمرین و بازخورد')).click()`,
    );
    await until(`!!document.querySelector('.review-card')`);
    assert.equal((await props()).submissions.length, 1);
    const created = (await props()).submissions[0].created_at;
    const expectedDate = new Intl.DateTimeFormat("fa-IR", {
        dateStyle: "medium",
        timeStyle: "short",
        timeZone: "Asia/Tehran",
    }).format(new Date(created));
    assert(
        await evaluate(
            `document.querySelector('.review-card').textContent.includes(${JSON.stringify(expectedDate)})`,
        ),
    );
    assert.equal(await evaluate("!!window.reviewInjected"), false);
}
const initial = verify();
try {
    await send("Emulation.setTimezoneOverride", {
        timezoneId: "America/New_York",
    });
    await login("coach");
    await teaching();
    if (!readonly) {
        assert.equal(
            initial.submission.review_version,
            0,
            "Completed fixture must use BROWSER_READONLY=1",
        );
        await evaluate(`document.querySelector('.review-card button').click()`);
        await until(`!!document.querySelector('.review-form')`);
        await fill(".review-form input[type=number]", 0);
        await fill(".review-form textarea", feedback);
        await responsive(".review-form", "review-form");
        await submit(".review-form");
        await until(
            `!document.querySelector('.review-form') && document.body.innerText.includes('نمره ۰ از ۲۰')`,
        );
        await networkIdle();
    } else assert.equal(initial.submission.review_version, 1);
    const accepted = verify();
    assert.equal(accepted.submission.review_version, 1);
    assert.equal(await patchReview(), 422);
    assert.deepEqual(verify(), accepted);
    await teaching();
    assert(
        await evaluate(
            `document.querySelector('.review-card').textContent.includes(${JSON.stringify(feedback)})`,
        ),
    );
    assert.equal(await evaluate("!!window.reviewInjected"), false);
    await responsive(".review-card", "reviewed");
    await login("admin");
    await teaching();
    assert.equal((await props()).submissions[0].score, 0);
    let denied = 0;
    for (const [role, phone] of [
        ["student", process.env.BROWSER_STUDENT_PHONE],
        ["org_admin", process.env.BROWSER_ORG_ADMIN_PHONE],
        ["coach", process.env.BROWSER_OTHER_COACH_PHONE],
    ]) {
        await login(role, phone);
        assert.equal(await patchReview(), 403);
        assert.equal(await status("/teaching/" + fixture.course), 403);
        denied++;
        assert.deepEqual(verify(), accepted);
    }
    await login("student", process.env.BROWSER_OTHER_STUDENT_PHONE);
    await goto("/notifications");
    assert.equal((await props()).notifications.total, 0);
    await login("student");
    await goto("/learning/" + fixture.enrollment + "?tab=assignments");
    assert(
        await evaluate(
            `document.querySelector('.assignment-card').textContent.includes('نمره ۰ از') && document.querySelector('.assignment-card').textContent.includes(${JSON.stringify(feedback)})`,
        ),
    );
    assert.equal(await evaluate("!!window.reviewInjected"), false);
    assert.equal(
        await evaluate(`!!document.querySelector('.submission-form')`),
        false,
    );
    await responsive(".assignment-card", "student-feedback");
    await goto("/notifications");
    const notifications = (await props()).notifications;
    assert.equal(notifications.total, 1);
    assert.equal(notifications.data[0].data.submission_id, fixture.submission);
    assert.deepEqual(verify(), accepted);
    if (readonly) assert.deepEqual(accepted, initial);
    assert.deepEqual(exceptions, []);
    assert.deepEqual(externalRequests, []);
    console.log(
        JSON.stringify({
            result: "passed",
            readonly,
            actual_zero_grade_this_run: !readonly,
            current_review_version: 1,
            review_history_rows: 1,
            database_notifications: 1,
            grade_audits: 1,
            independent_hashes: 25,
            readonly_whole_table_hashes: readonly ? 29 : null,
            prior_private_files_preserved: Object.keys(accepted.files).length,
            stale_retry422: true,
            unauthorized_roles403: denied,
            admin_current_grade_visible: true,
            student_zero_feedback_and_own_notification: true,
            other_student_notifications_empty: true,
            literal_script_not_executed: true,
            tehran_datetime_in_new_york_browser: true,
            viewports: [320, 390, 768, 1440],
            external_requests: 0,
            screenshots: readonly ? 2 : 3,
            real_educational_grades_or_credentials: false,
        }),
    );
} finally {
    socket.close();
    await fetch("http://127.0.0.1:9222/json/close/" + target.id);
}
