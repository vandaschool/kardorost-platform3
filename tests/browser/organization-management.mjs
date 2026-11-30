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
    new URL(base).port === "8055" &&
        process.env.DB_DATABASE ===
            "/tmp/kardorost-organization-management-browser.sqlite" &&
        process.env.BROWSER_PHP_BINARY,
    "Owned five-user organization-management fixture only",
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
    focus = "[data-organization-current]",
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
        readFileSync("/tmp/kardorost-phase106-browser-config.json", "utf8"),
    );
    const code = String.raw`require 'vendor/autoload.php';$app=require 'bootstrap/app.php';$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();if(\App\Models\User::count()!==5||\App\Models\User::where('name','like','بررسی سازمان صرفاً آزمایشی %')->count()!==5||\App\Models\Course::count()!==1||\App\Models\Course::sole()->slug!=='software-organization-management106'||\App\Models\Organization::count()!==1||\App\Models\Cohort::count()!==1||\App\Models\Enrollment::count()!==1||\App\Models\OrganizationLicense::count()!==1||\App\Models\OrganizationInvoice::count()!==1||\App\Models\Payment::exists()||\App\Models\Installment::exists()){throw new RuntimeException('Only owned software-only organization106 fixture');}$hash=fn($r)=>hash('sha256',json_encode($r->getAttributes(),JSON_THROW_ON_ERROR));$org=\App\Models\Organization::sole();$c=\App\Models\Cohort::sole();$s=app(\App\Services\OrganizationManagement::class);$cs=app(\App\Services\CohortManagement::class);$r=\App\Models\OrganizationManagementState::where('organization_id',$org->id)->first();$cr=\App\Models\CohortManagementState::where('cohort_id',$c->id)->first();$ind=[];foreach(['courses','organization_licenses','organization_seats','organization_invoices','organization_payment_allocations','payments','payment_allocations','installments','cohort_installments','lesson_progress','assessment_attempts','learning_reward_events','course_certificates','consultation_grants','enrollments']as$t){$ind[$t]=hash('sha256',json_encode(\Illuminate\Support\Facades\DB::table($t)->orderBy('id')->get()->all(),JSON_THROW_ON_ERROR));}$ind['organization_user']=hash('sha256',json_encode(\Illuminate\Support\Facades\DB::table('organization_user')->orderBy('organization_id')->orderBy('user_id')->get()->all(),JSON_THROW_ON_ERROR));echo json_encode(['organization'=>['id'=>$org->id,'source'=>$s->source($org),'fingerprint'=>$s->fingerprint($org),'hash'=>$hash($org),'revision'=>$r?->revision??0,'state_hash'=>$r?$hash($r):null,'changes'=>$r?$r->changes()->orderBy('number')->get()->map(fn($h)=>['number'=>$h->number,'hash'=>$hash($h),'history'=>$s->history($r,$h)])->all():[],'commitments'=>$s->commitments($org)],'cohort'=>['id'=>$c->id,'source'=>$cs->source($c),'fingerprint'=>$cs->fingerprint($c),'hash'=>$hash($c),'revision'=>$cr?->revision??0,'state_hash'=>$cr?$hash($cr):null,'changes'=>$cr?$cr->changes()->orderBy('number')->get()->map(fn($h)=>['number'=>$h->number,'hash'=>$hash($h),'history'=>$cs->history($cr,$h)])->all():[]],'audit_hash'=>hash('sha256',json_encode(\App\Models\AuditEvent::where(fn($q)=>$q->where('action','organization.management_updated')->orWhere('action','like','cohort.management_%'))->orderBy('id')->get()->map($hash)->all(),JSON_THROW_ON_ERROR)),'independent'=>$ind],JSON_THROW_ON_ERROR);`;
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
        current.organization.revision === 3 && current.cohort.revision === 2;
    assert.deepEqual(current.independent, config.independent);
    const edit = "/admin/organizations/" + config.organization_id + "/edit";
    const patch = "/admin/organizations/" + config.organization_id;
    const cohortEdit = "/admin/cohorts/" + config.cohort_id + "/edit";
    const finalName =
        'دانشگاه نهایی صرفاً آزمایشی۱۰۶ <img src=x onerror="window.organizationXss=1">';
    const reason = "دلیل خصوصی تعلیق صرفاً آزمایشی۱۰۶ <b>صرفاً متن</b>";
    async function jsonRequest(method, path, payload) {
        lease();
        return evaluate(
            `(async()=>{const r=await fetch(${JSON.stringify(path)},{method:${JSON.stringify(method)},headers:{Accept:'application/json','Content-Type':'application/json','X-CSRF-TOKEN':document.querySelector('meta[name=csrf-token]').content},body:JSON.stringify(${JSON.stringify(payload)})});await r.text();return r.status})()`,
        );
    }
    async function saveOrganization(fields, pause = false, resume = false) {
        const before = state();
        await login("admin");
        await goto(edit);
        assert.deepEqual(state(), before, "Editor GET is read only");
        for (const [name, value] of Object.entries(fields))
            await fill("[name=organization_" + name + "]", value);
        if (pause) await fill("[name=organization_reason]", reason);
        assert(
            await evaluate(
                "document.querySelector('[data-organization-edit] button.btn.primary').disabled",
            ),
        );
        if (resume) await click("[data-organization-resume-review] input");
        await click("[name=organization_reviewed]");
        await submit("[data-organization-edit]");
        await until(
            "!document.querySelector('[name=organization_reviewed]').checked",
        );
        await networkIdle();
        current = state();
        assert.equal(
            current.organization.revision,
            before.organization.revision + 1,
        );
        assert.deepEqual(
            current.organization.changes.slice(0, -1),
            before.organization.changes,
        );
        assert.deepEqual(current.cohort, before.cohort);
        assert.deepEqual(current.independent, config.independent);
    }
    async function capacity(value) {
        const before = state();
        await login("admin");
        await goto(cohortEdit);
        await fill("[name=cohort_capacity]", String(value));
        await click("[name=cohort_reviewed]");
        await submit("[data-cohort-edit]");
        await until(
            "!document.querySelector('[name=cohort_reviewed]').checked",
        );
        await networkIdle();
        current = state();
        assert.equal(current.cohort.revision, before.cohort.revision + 1);
        assert.equal(current.cohort.source.capacity, value);
        assert.deepEqual(
            current.organization.changes,
            before.organization.changes,
        );
        assert.deepEqual(current.independent, config.independent);
    }
    console.log(
        "Organization revision " +
            current.organization.revision +
            " cohort revision " +
            current.cohort.revision,
    );
    if (current.organization.revision === 0)
        await saveOrganization({ name: finalName, type: "university" });
    if (current.organization.revision === 1)
        await saveOrganization({ status: "suspended" }, true);
    if (current.organization.revision === 2) {
        await login("organization", process.env.BROWSER_ORGANIZATION_PHONE);
        await goto("/organization");
        assert(
            await evaluate(
                "!!document.querySelector('[data-inactive-organization]')",
            ),
        );
        await responsive();
        assert.equal(
            await evaluate(
                `document.body.textContent.includes(${JSON.stringify(reason)})`,
            ),
            false,
        );
        assert.equal(
            await status("/organization/members/" + config.student_id),
            403,
        );
        assert.equal(await status("/organization/licenses"), 403);
        await screenshot(
            "/tmp/kardorost-phase106-paused-manager-mobile.png",
            true,
            "[data-inactive-organization]",
        );
        await login("student");
        await goto("/learning/" + config.enrollment_id);
        await responsive();
        assert.deepEqual(state(), current);
        if (current.cohort.revision === 0) await capacity(1);
        if (current.cohort.revision === 1) {
            await login("admin");
            await goto(edit);
            await fill("[name=organization_status]", "active");
            await until(
                "!!document.querySelector('[data-organization-resume-review] input')",
            );
            assert(
                await evaluate(
                    "document.querySelector('[data-organization-resume-review] input').disabled",
                ),
            );
            await click("[name=organization_reviewed]");
            assert(
                await evaluate(
                    "document.querySelector('[data-organization-edit] button.btn.primary').disabled",
                ),
            );
            const before = state();
            assert.equal(
                await jsonRequest("PATCH", patch, {
                    revision: current.organization.revision,
                    fingerprint: current.organization.fingerprint,
                    definition: {
                        ...current.organization.source,
                        status: "active",
                    },
                    reviewed: true,
                    resume_reviewed: true,
                }),
                422,
            );
            assert.deepEqual(state(), before);
            await capacity(3);
        }
        await saveOrganization({ status: "active" }, false, true);
    }
    assert.equal(current.organization.revision, 3);
    assert.equal(current.cohort.revision, 2);
    assert.equal(current.organization.source.name, finalName);
    assert.equal(current.organization.source.type, "university");
    assert.equal(current.organization.source.status, "active");
    assert(current.organization.changes.every((c) => c.history));
    assert.equal(current.organization.changes[1].history.reason, reason);
    assert.equal(current.organization.commitments[0].unused_seats, 2);
    assert.equal(current.cohort.source.capacity, 3);
    assert.deepEqual(current.independent, config.independent);
    const completed = current;
    await login("admin");
    await goto("/admin/organizations");
    await responsive();
    assert(
        await evaluate(
            "!!document.querySelector('[data-organization-management-edit]')",
        ),
    );
    await goto(edit + "?change=2");
    await responsive();
    assert(
        await evaluate(
            `document.querySelector('[data-organization-history]').textContent.includes(${JSON.stringify(reason)})`,
        ),
    );
    assert(
        await evaluate(
            `document.querySelector('[data-organization-current]').textContent.includes(${JSON.stringify(finalName)})`,
        ),
    );
    assert.equal(
        await evaluate(
            "document.querySelector('[data-organization-current] img')===null && !window.organizationXss",
        ),
        true,
    );
    await screenshot("/tmp/kardorost-phase106-organization-editor-mobile.png");
    assert.equal(
        await jsonRequest("PATCH", patch, {
            revision: 0,
            fingerprint: "0".repeat(64),
            definition: {
                ...current.organization.source,
                name: "Old stale form106",
            },
            reviewed: true,
        }),
        422,
    );
    await login("organization", process.env.BROWSER_ORGANIZATION_PHONE);
    await goto("/organization");
    await responsive();
    assert.equal(
        await evaluate(
            "document.querySelector('[data-inactive-organization]')===null",
        ),
        true,
    );
    assert.equal(
        await status("/organization/members/" + config.student_id),
        200,
    );
    assert.equal(
        await evaluate(
            `document.body.textContent.includes(${JSON.stringify(reason)})`,
        ),
        false,
    );
    await screenshot(
        "/tmp/kardorost-phase106-active-manager-mobile.png",
        true,
        "main",
    );
    await login("student");
    await goto("/learning/" + config.enrollment_id);
    assert.deepEqual(state(), completed);
    for (const [role, phone] of [
        ["student", process.env.BROWSER_STUDENT_PHONE],
        ["coach", process.env.BROWSER_COACH_PHONE],
        ["organization", process.env.BROWSER_ORGANIZATION_PHONE],
    ]) {
        await login(role, phone);
        assert.equal(await status(edit + "?change=2"), 403);
        assert.equal(
            await jsonRequest("PATCH", patch, { revision: 3, reviewed: true }),
            403,
        );
    }
    assert.deepEqual(
        state(),
        completed,
        "Private sources, history, frozen invoice name, membership, licence, learning and audit unchanged",
    );
    if (readonly)
        assert.deepEqual(
            completed,
            initial,
            "Completed replay does not pause, resume, change capacity or renew expiry",
        );
    assert.deepEqual(externalRequests, []);
    assert.deepEqual(exceptions, []);
    console.log(
        JSON.stringify({
            result: "passed",
            mode: readonly
                ? "completed_read_only"
                : "positive_and_completed_read_only",
            organization_revision: 3,
            cohort_revision: 2,
            encrypted_organization_history_rows: 3,
            independent_hashes_unchanged: 16,
            suspension_preserves_prior_learning_and_frozen_invoice_name: true,
            reactivation_requires_current_capacity_and_separate_review: true,
            private_reason_not_in_manager_portal: true,
            roles_GET_PATCH_403: 3,
            stale_revision_422: true,
            external_requests: 0,
            viewports: [320, 390, 768, 1440],
            actual_sales_funds_or_sessions: false,
        }),
    );
} finally {
    await send("Page.close");
    socket.close();
}
