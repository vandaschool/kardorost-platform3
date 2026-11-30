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
    new URL(base).port === "8056" &&
        process.env.DB_DATABASE ===
            "/tmp/kardorost-organization-creation-browser.sqlite" &&
        process.env.BROWSER_PHP_BINARY,
    "Owned five-user organization-creation fixture only",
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
async function screenshot(
    path,
    reload = true,
    focus = "[data-organization-create]",
) {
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

try {
    const config = JSON.parse(
        readFileSync("/tmp/kardorost-phase107-browser-config.json", "utf8"),
    );
    const code = String.raw`require 'vendor/autoload.php';$app=require 'bootstrap/app.php';$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();if(\App\Models\User::count()!==5||\App\Models\User::where('name','like','بررسی ساخت سازمان صرفاً آزمایشی %')->count()!==5||\App\Models\Course::exists()||\App\Models\Organization::count()>2||\App\Models\OrganizationCreationRequest::count()>2||\App\Models\Payment::exists()||\App\Models\Enrollment::exists()){throw new RuntimeException('Only owned organization107 fixture');}$tables=['organizations','organization_user','organization_creation_requests','organization_management_states','organization_management_changes'];$source=[];foreach($tables as$t){$rows=\Illuminate\Support\Facades\DB::table($t)->get()->map(fn($r)=>json_encode($r,JSON_THROW_ON_ERROR))->all();sort($rows,SORT_STRING);$source[$t]=hash('sha256',json_encode($rows,JSON_THROW_ON_ERROR));}$source['audit']=hash('sha256',json_encode(\App\Models\AuditEvent::whereIn('action',['organization.created','organization.management_updated'])->orderBy('id')->get()->map(fn($r)=>$r->getAttributes())->all(),JSON_THROW_ON_ERROR));$ind=[];foreach(['courses','cohorts','organization_licenses','organization_seats','organization_invoices','organization_payment_allocations','payments','payment_allocations','installments','cohort_installments','lesson_progress','assessment_attempts','course_certificates','consultation_grants','enrollments']as$t){$ind[$t]=hash('sha256',json_encode(\Illuminate\Support\Facades\DB::table($t)->orderBy('id')->get()->all(),JSON_THROW_ON_ERROR));}echo json_encode(['organizations'=>\App\Models\Organization::orderBy('id')->get()->map(fn($r)=>$r->only('id','name','type','status'))->all(),'ledger'=>\App\Models\OrganizationCreationRequest::orderBy('id')->get()->map(fn($r)=>$r->only('organization_id','actor_id','manager_id'))->all(),'management_revisions'=>\App\Models\OrganizationManagementState::orderBy('organization_id')->get()->map(fn($r)=>$r->only('organization_id','revision'))->all(),'manager'=>\App\Models\User::where('phone','989121234563')->sole()->only('id','access_revision'),'manager_roles'=>\App\Models\User::where('phone','989121234563')->sole()->roleKeys(),'source'=>$source,'independent'=>$ind],JSON_THROW_ON_ERROR);`;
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
    let current = state();
    const initial = current;
    const readonly =
        current.organizations.length === 2 &&
        current.organizations[0].status === "suspended";
    const checkpoint = "/tmp/kardorost-phase107-browser-requests.json";
    let requests;
    if (current.organizations.length)
        requests = JSON.parse(readFileSync(checkpoint, "utf8"));
    else requests = [];
    const firstName =
        'سازمان ساخت صرفاً آزمایشی۱۰۷ <img src=x onerror="window.creationXss=1">';
    const editedName = "دانشگاه تغییرکرده پس از ساخت صرفاً آزمایشی۱۰۷";
    async function jsonRequest(payload) {
        lease();
        return evaluate(
            `(async()=>{const r=await fetch('/admin/organizations',{method:'POST',headers:{Accept:'application/json','Content-Type':'application/json','X-CSRF-TOKEN':document.querySelector('meta[name=csrf-token]').content},body:JSON.stringify(${JSON.stringify(payload)})});await r.text();return r.status})()`,
        );
    }
    async function openCreate() {
        if (await evaluate("location.pathname!=='/admin/organizations'"))
            await goto("/admin/organizations");
        await click(".page-intro button");
        await until("!!document.querySelector('[data-organization-create]')");
    }
    async function create(name, type) {
        const before = state();
        await openCreate();
        const key = await evaluate(
            "document.querySelector('[data-organization-create] [name=request_key]').value",
        );
        assert(
            !requests.some((r) => r.request_key === key),
            "New successful form gets a new request UUID",
        );
        await fill("[name=organization_create_name]", name);
        await fill("[name=organization_create_type]", type);
        await fill("[name=organization_create_phone]", "۰۹۱۲۱۲۳۴۵۶۳");
        assert(
            await evaluate(
                "document.querySelector('[data-organization-create] button.btn.primary').disabled",
            ),
        );
        await click("[name=organization_create_reviewed]");
        await fill("[name=organization_create_name]", name + " ");
        await until(
            "!document.querySelector('[name=organization_create_reviewed]').checked",
        );
        await fill("[name=organization_create_name]", name);
        await click("[name=organization_create_reviewed]");
        await responsive();
        if (requests.length === 0)
            await screenshot(
                "/tmp/kardorost-phase107-create-form-mobile.png",
                false,
                "[data-organization-create]",
            );
        const request = {
            name,
            type,
            phone: "۰۹۱۲۱۲۳۴۵۶۳",
            request_key: key,
            reviewed: true,
        };
        requests.push(request);
        lease();
        await writeFile(checkpoint, JSON.stringify(requests), { mode: 0o600 });
        await submit("[data-organization-create]");
        await until("!document.querySelector('[data-organization-create]')");
        await networkIdle();
        current = state();
        assert.equal(
            current.organizations.length,
            before.organizations.length + 1,
        );
        assert.equal(current.ledger.length, current.organizations.length);
        assert.deepEqual(current.independent, config.independent);
        assert.equal(current.manager.access_revision, 2);
        assert(
            current.manager_roles.includes("student") &&
                current.manager_roles.includes("org_admin"),
        );
    }
    console.log("Organization creation count " + current.organizations.length);
    await login("admin");
    if (current.organizations.length === 0)
        await create(firstName, "university");
    if (current.organizations.length === 1)
        await create("شرکت دوم صرفاً آزمایشی۱۰۷", "company");
    assert.equal(requests.length, 2);
    assert.notEqual(requests[0].request_key, requests[1].request_key);
    await goto("/admin/organizations");
    const beforeReplay = state();
    assert.equal(await jsonRequest(requests[0]), 200);
    assert.deepEqual(
        state(),
        beforeReplay,
        "Replay does not create membership role or audit",
    );
    assert.equal(
        await jsonRequest({ ...requests[0], name: "Conflicting source107" }),
        422,
    );
    assert.deepEqual(state(), beforeReplay);
    assert.equal(await jsonRequest({ ...requests[0], reviewed: false }), 422);
    assert.deepEqual(state(), beforeReplay);
    if (current.organizations[0].status === "active") {
        assert(
            await evaluate(
                `document.body.textContent.includes(${JSON.stringify(firstName)})`,
            ),
        );
        assert(
            await evaluate(
                "!window.creationXss && document.querySelector('.simple-row img')===null",
            ),
        );
        await goto(
            "/admin/organizations/" + current.organizations[0].id + "/edit",
        );
        await fill("[name=organization_name]", editedName);
        await fill("[name=organization_status]", "suspended");
        await fill("[name=organization_reason]", "دلیل خصوصی تعلیق آزمایشی۱۰۷");
        await click("[name=organization_reviewed]");
        await submit("[data-organization-edit]");
        await until(
            "!document.querySelector('[name=organization_reviewed]').checked",
        );
        await networkIdle();
        current = state();
    }
    assert.equal(current.organizations[0].name, editedName);
    assert.equal(current.organizations[0].status, "suspended");
    assert.equal(current.organizations[1].status, "active");
    assert.equal(current.management_revisions[0].revision, 1);
    const completed = current;
    assert.equal(await jsonRequest(requests[0]), 200);
    assert.deepEqual(
        state(),
        completed,
        "Original creation replay cannot reopen or rename the edited organization",
    );
    await goto("/admin/organizations");
    await responsive();
    await screenshot(
        "/tmp/kardorost-phase107-created-organizations-mobile.png",
        true,
        "main",
    );
    await login("student", process.env.BROWSER_MANAGER_PHONE);
    await goto("/organization");
    await responsive();
    assert(
        await evaluate(
            "!!document.querySelector('[data-inactive-organization]')",
        ),
    );
    assert(
        await evaluate(
            "document.body.textContent.includes('شرکت دوم صرفاً آزمایشی۱۰۷')",
        ),
    );
    for (const [role, phone] of [
        ["student", process.env.BROWSER_STUDENT_PHONE],
        ["coach", process.env.BROWSER_COACH_PHONE],
        ["organization", process.env.BROWSER_ORGANIZATION_PHONE],
    ]) {
        await login(role, phone);
        assert.equal(await status("/admin/organizations"), 403);
        assert.equal(await jsonRequest(requests[0]), 403);
    }
    assert.deepEqual(state(), completed);
    assert.deepEqual(current.independent, config.independent);
    if (readonly)
        assert.deepEqual(
            completed,
            initial,
            "Completed replay does not create or edit any organization",
        );
    assert.deepEqual(externalRequests, []);
    assert.deepEqual(exceptions, []);
    console.log(
        JSON.stringify({
            result: "passed",
            mode: readonly
                ? "completed_read_only"
                : "positive_and_completed_read_only",
            organizations: 2,
            creation_ledgers: 2,
            first_organization_suspended_management_revision: 1,
            second_organization_active: true,
            original_student_role_preserved: true,
            manager_access_revision: 2,
            distinct_successful_form_UUIDs: true,
            exact_replays_create_no_rows: true,
            changed_payload_and_missing_review_422: true,
            replay_does_not_reopen_or_rename: true,
            independent_hashes_unchanged: 15,
            roles_GET_POST_403: 3,
            external_requests: 0,
            viewports: [320, 390, 768, 1440],
            actual_sales_funds_or_courses: false,
        }),
    );
} finally {
    await send("Page.close");
    socket.close();
}
