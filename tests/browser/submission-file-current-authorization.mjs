import { execFileSync } from "node:child_process";
import { readFileSync } from "node:fs";
import assert from "node:assert/strict";
import { writeFile } from "node:fs/promises";
const base = process.env.BROWSER_BASE_URL;
const password = process.env.BROWSER_PASSWORD;
const fixturePort = "8075";
const fixtureDatabase = "/tmp/kardorost-phase126-file-browser.sqlite";
const fixtureConfig = "/tmp/kardorost-phase126-browser-config.json";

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
    "Owned phase126 file fixture only",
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
                `/tmp/kardorost-phase126-geometry-${crypto.randomUUID()}.png`,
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
                `/tmp/kardorost-phase126-${process.env.BROWSER_CAPTURE_PREFIX || ""}${name}-mobile.png`,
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
    const code = String.raw`require 'vendor/autoload.php';$app=require 'bootstrap/app.php';$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();if(config('database.connections.sqlite.database')!=='/tmp/kardorost-phase126-file-browser.sqlite')throw new RuntimeException('Owned fixture only');$c=json_decode(file_get_contents('/tmp/kardorost-phase126-browser-config.json'),true);$out=[];foreach([...array_keys($c['independent']),'submissions','submission_reviews','notifications','audit_events']as$t){$rows=\Illuminate\Support\Facades\DB::table($t)->get()->map(fn($r)=>json_encode($r,JSON_THROW_ON_ERROR))->all();sort($rows);$out[$t]=hash('sha256',json_encode($rows,JSON_THROW_ON_ERROR));}$files=[];foreach(\Illuminate\Support\Facades\Storage::disk('learning')->allFiles()as$f)$files[$f]=hash('sha256',\Illuminate\Support\Facades\Storage::disk('learning')->get($f));ksort($files);$s=\App\Models\Submission::sole();echo json_encode(['hashes'=>$out,'files'=>$files,'private_visibility'=>\Illuminate\Support\Facades\Storage::disk('learning')->getVisibility($s->file_path),'public_file_exists'=>\Illuminate\Support\Facades\Storage::disk('public')->exists($s->file_path),'submission'=>$s->getAttributes(),'audits'=>\Illuminate\Support\Facades\DB::table('audit_events')->orderBy('id')->get()->all()]);`;
    return JSON.parse(
        execFileSync(php, ["-r", code], {
            cwd: process.cwd(),
            env,
            encoding: "utf8",
        }),
    );
}
async function download(expected) {
    const result = await evaluate(
        `fetch('/submissions/${fixture.submission}/file').then(async r=>{const b=await r.arrayBuffer();const digest=await crypto.subtle.digest('SHA-256',b);return {status:r.status,sha:Array.from(new Uint8Array(digest)).map(x=>x.toString(16).padStart(2,'0')).join(''),type:r.headers.get('content-type'),cache:r.headers.get('cache-control'),disposition:r.headers.get('content-disposition'),robots:r.headers.get('x-robots-tag'),referrer:r.headers.get('referrer-policy'),nosniff:r.headers.get('x-content-type-options')};})`,
    );
    assert.equal(result.status, expected);
    if (expected === 200) {
        assert.equal(result.sha, fixture.uploaded_sha256);
        assert(result.type.includes("application/pdf"));
        assert(
            result.cache.includes("private") &&
                result.cache.includes("no-store"),
        );
        assert(
            result.disposition.includes("attachment") &&
                result.disposition.includes("software-only126.pdf"),
        );
        assert.equal(result.robots, "noindex, nofollow, noarchive");
        assert.equal(result.referrer, "no-referrer");
        assert.equal(result.nosniff, "nosniff");
    }
    return result;
}
async function teaching() {
    await goto("/teaching/" + fixture.course);
    await evaluate(
        `Array.from(document.querySelectorAll('nav.learning-tabs button')).find(b=>b.textContent.includes('تمرین و بازخورد')).click()`,
    );
    await until(`!!document.querySelector('.review-card')`);
    assert(
        await evaluate(
            `!!document.querySelector('a[href$="/submissions/${fixture.submission}/file"]')`,
        ),
    );
}
const initial = snapshot();
for (const [table, hash] of Object.entries(fixture.independent))
    assert.equal(initial.hashes[table], hash);
assert.deepEqual(initial.files, fixture.private_files);
assert.equal(
    Object.keys(initial.files).length,
    Object.keys(fixture.prior_private_files).length + 1,
);
assert.equal(
    initial.files[fixture.original_submission.file_path],
    fixture.uploaded_sha256,
);
assert.equal(initial.private_visibility, "private");
assert.equal(initial.public_file_exists, false);
try {
    await send("Emulation.setTimezoneOverride", {
        timezoneId: "America/New_York",
    });
    await login("student");
    await goto("/learning/" + fixture.enrollment + "?tab=assignments");
    assert(
        await evaluate(
            `!!document.querySelector('a[href$="/submissions/${fixture.submission}/file"]')`,
        ),
    );
    await download(200);
    await responsive(".assignment-card", "owner-file");
    await login("coach");
    await teaching();
    await download(200);
    await responsive(".review-card", "coach-file");
    await login("admin");
    await teaching();
    await download(200);
    await login("org_admin");
    await goto("/organization/members/" + fixture.users[0]);
    assert(
        await evaluate(
            `!!document.querySelector('a[href$="/submissions/${fixture.submission}/file"]')`,
        ),
    );
    await download(200);
    await responsive("main", "organization-file");
    await goto("/organization");
    assert.equal((await props()).organization.id, fixture.organization);
    lease();
    await fill(
        ".organization-intro select",
        String(fixture.other_organization),
    );
    await networkIdle();
    await goto("/organization");
    assert.equal((await props()).organization.id, fixture.other_organization);
    await download(403);
    assert.equal(
        await status("/organization/members/" + fixture.users[0]),
        403,
    );
    await login("student", process.env.BROWSER_OTHER_STUDENT_PHONE);
    await download(403);
    await login("coach", process.env.BROWSER_OTHER_COACH_PHONE);
    await download(403);
    await login("org_admin", process.env.BROWSER_OTHER_MANAGER_PHONE);
    await download(403);
    assert.equal(
        await status("/storage/" + fixture.original_submission.file_path),
        403,
    );
    const final = snapshot();
    assert.deepEqual(
        final.audits.slice(0, initial.audits.length),
        initial.audits,
    );
    assert.equal(final.audits.length, initial.audits.length + 1);
    const view = final.audits.at(-1);
    assert.equal(view.action, "organization.report_viewed");
    assert.equal(view.actor_id, fixture.users[3]);
    assert.equal(view.subject_type, "user");
    assert.equal(view.subject_id, fixture.users[0]);
    assert.deepEqual(JSON.parse(view.metadata), {
        organization_id: fixture.organization,
    });
    const comparable = (value) => {
        const copy = structuredClone(value);
        delete copy.hashes.audit_events;
        delete copy.audits;
        return copy;
    };
    assert.deepEqual(comparable(final), comparable(initial));
    assert.equal(await evaluate("!!window.reviewInjected"), false);
    assert.deepEqual(exceptions, []);
    assert.deepEqual(externalRequests, []);
    console.log(
        JSON.stringify({
            result: "passed",
            unrelated_business_data_unchanged: true,
            whole_table_hashes_unchanged: 28,
            prior_audits_preserved: initial.audits.length,
            report_view_audits_this_run: 1,
            prior_private_files_preserved: Object.keys(
                fixture.prior_private_files,
            ).length,
            private_files_unchanged: Object.keys(initial.files).length,
            actual_fixture_uploads: 1,
            actual_uploads_this_browser_run: 0,
            authorized_exact_SHA_and_PDF_headers: 4,
            unauthorized_current_scopes403: 4,
            selected_organization_actual_UI_switch: true,
            foreign_member_report403: true,
            public_storage403: true,
            external_requests: 0,
            viewports: [320, 390, 768, 1440],
            screenshots: 3,
            no_grades_or_credentials_created: true,
        }),
    );
} finally {
    socket.close();
    await fetch("http://127.0.0.1:9222/json/close/" + target.id);
}
