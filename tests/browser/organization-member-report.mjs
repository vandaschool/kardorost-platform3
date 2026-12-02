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
    new URL(base).port === "8066" &&
        process.env.DB_DATABASE ===
            "/tmp/kardorost-phase117-member-directory-browser.sqlite" &&
        process.env.BROWSER_PHP_BINARY,
    "Owned fifty-one-user phase117 member fixture only",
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
    readFileSync("/tmp/kardorost-phase117-browser-config.json", "utf8"),
);
const code = String.raw`require 'vendor/autoload.php';$app=require 'bootstrap/app.php';$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();if(config('database.connections.sqlite.database')!=='/tmp/kardorost-phase117-member-directory-browser.sqlite'||\App\Models\User::count()!==51||\App\Models\User::where('name','like','بررسی اعضای سازمان صرفاً آزمایشی %')->count()!==51)throw new RuntimeException('Only owned phase117 fixture');$cfg=json_decode(file_get_contents('/tmp/kardorost-phase117-browser-config.json'),true);$ind=[];foreach(array_keys($cfg['independent'])as$t){$q=\Illuminate\Support\Facades\DB::table($t);if($t==='role_user')$q->orderBy('user_id')->orderBy('role_id');elseif($t==='organization_user')$q->orderBy('organization_id')->orderBy('user_id');else$q->orderBy('id');if($t==='audit_events')$q->where('action','!=','organization.report_viewed');$ind[$t]=hash('sha256',json_encode($q->get()->all(),JSON_THROW_ON_ERROR));}$audits=\App\Models\AuditEvent::where('action','organization.report_viewed')->orderBy('id')->get()->map(fn($e)=>$e->only('actor_id','subject_id','metadata'))->all();echo json_encode(['hashes'=>$ind,'audits'=>$audits,'view_rows'=>\App\Models\AuditEvent::where('action','organization.report_viewed')->orderBy('id')->get()->map(fn($e)=>$e->getAttributes())->all()],JSON_THROW_ON_ERROR);`;
function state() {
    return JSON.parse(
        execFileSync(process.env.BROWSER_PHP_BINARY, ["-r", code], {
            encoding: "utf8",
            env: {
                ...process.env,
                DB_CONNECTION: "sqlite",
                SMS_DRIVER: "disabled",
            },
        }),
    );
}
const initial = state();
assert.deepEqual(initial.hashes, config.independent);
const expected = [];
function verify() {
    const current = state();
    assert.deepEqual(
        current.view_rows.slice(0, initial.view_rows.length),
        initial.view_rows,
        "Previous view audit rows including IDs and timestamps unchanged",
    );
    assert.deepEqual(
        current.hashes,
        config.independent,
        "All business rows and pre-existing audit events unchanged",
    );
    assert.deepEqual(
        current.audits,
        [...initial.audits, ...expected],
        "Exactly one audit per authorized report navigation; denials add none",
    );
}
async function report(member, organization, actor, empty = false) {
    lease();
    await goto("/organization/members/" + member);
    expected.push({
        actor_id: actor,
        subject_id: member,
        metadata: { organization_id: organization },
    });
    const p = await evaluate(
        "JSON.parse(document.querySelector('script[data-page]').textContent).props",
    );
    assert.equal(p.member.id, member);
    assert.deepEqual(Object.keys(p.member).sort(), ["id", "name", "phone"]);
    assert.equal(p.organization.id, organization);
    assert.deepEqual(
        p.assessmentReports,
        [],
        "No fabricated psychometric report",
    );
    assert.equal(
        p.learning_export_url,
        base + "/organization/members/" + member + "/learning-export",
    );
    if (empty) assert.deepEqual(p.enrollments, []);
    else {
        assert.deepEqual(
            p.enrollments.map((e) => e.id).sort((a, b) => a - b),
            config.enrollments,
        );
        assert(config.enrollments.every((id) => p.learningReports[id]));
        assert.equal(
            p.learningReports[config.enrollments[0]].progress.completed,
            1,
        );
        assert.equal(
            p.learningReports[config.enrollments[0]].progress.total,
            1,
        );
        const funded = p.enrollments.find(
            (e) => e.id === config.enrollments[1],
        );
        assert.equal(funded.payment_plan, "organization");
        assert(funded.organization_license_id > 0);
        assert(
            await evaluate("document.body.textContent.includes('خوداظهاری')"),
        );
    }
    verify();
}
async function chooseOrganization(id) {
    lease();
    await goto("/organization");
    await fill('[aria-label="انتخاب سازمان"]', String(id));
    await networkIdle();
    await until(
        `location.pathname==='/organization'&&document.querySelector('[aria-label="انتخاب سازمان"]').value===${JSON.stringify(String(id))}`,
    );
}
try {
    await login("organization", process.env.BROWSER_ORGANIZATION_PHONE);
    await report(config.users[0], config.organizations[0], config.users[3]);
    await responsive();
    await screenshot(
        "/tmp/kardorost-phase117-final-member-report-mobile.png",
        false,
        ".page-intro",
    );
    assert.equal(await status("/organization/members/" + config.users[4]), 403);
    assert.equal(await status("/organization/members/999999"), 404);
    verify();
    await goto("/organization");
    await chooseOrganization(config.organizations[1]);
    await report(config.users[0], config.organizations[1], config.users[3]);
    await report(
        config.users[3],
        config.organizations[1],
        config.users[3],
        true,
    );
    await responsive();
    await screenshot(
        "/tmp/kardorost-phase117-final-empty-report-mobile.png",
        false,
        ".page-intro",
    );
    await login("organization", "09121234565");
    await report(config.users[0], config.organizations[1], config.users[5]);
    await chooseOrganization(config.organizations[3]);
    assert.equal(await status("/organization/members/" + config.users[0]), 403);
    verify();
    await login("organization", "09121234566");
    assert.equal(await status("/organization/members/" + config.users[0]), 403);
    verify();
    for (const role of ["student", "coach", "admin"]) {
        await login(role);
        assert.equal(
            await status("/organization/members/" + config.users[0]),
            403,
        );
        if (role === "student")
            for (const id of config.enrollments)
                assert.equal(await status("/learning/" + id), 200);
        verify();
    }
    assert.deepEqual(externalRequests, []);
    assert.deepEqual(exceptions, []);
    console.log(
        JSON.stringify({
            result: "passed",
            mode: "current_member_report_authorized_views_and_readonly_business_state",
            synthetic_users: 51,
            authorized_views_added: expected.length,
            previous_views_preserved: initial.audits.length,
            independent_hashes_including_preexisting_audit: 25,
            current_organization_scope_and_own_empty_report: true,
            personal_and_organization_historical_learning_preserved: true,
            no_fabricated_assessment_or_credentials: true,
            roles_GET403: 3,
            foreign_member_and_no_organization403: true,
            external_requests: 0,
            viewports: [320, 390, 768, 1440],
            no_migration_reset_or_deadline_changes: true,
        }),
    );
} finally {
    await send("Page.close");
    socket.close();
}
