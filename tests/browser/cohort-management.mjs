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
    new URL(base).port === "8054" &&
        process.env.DB_DATABASE ===
            "/tmp/kardorost-cohort-management-browser.sqlite" &&
        process.env.BROWSER_PHP_BINARY,
    "Owned five-user cohort-management fixture only",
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
    focus = "[data-cohort-current]",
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
        readFileSync("/tmp/kardorost-phase105-browser-config.json", "utf8"),
    );
    const code = String.raw`require 'vendor/autoload.php';$app=require 'bootstrap/app.php';$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();if(\App\Models\User::count()!==5||\App\Models\User::where('name','like','بررسی نوبت صرفاً آزمایشی %')->count()!==5||\App\Models\Course::count()!==1||\App\Models\Course::sole()->slug!=='software-cohort-management105'||\App\Models\Course::sole()->price!==0||\App\Models\Cohort::count()>2||\App\Models\CohortManagementChange::count()>6||\App\Models\Enrollment::count()>2||\App\Models\OrganizationLicense::count()!==1||\App\Models\Payment::exists()||\App\Models\Installment::exists()){throw new RuntimeException('Only the owned software-only cohort105 fixture.');}$hash=fn($r)=>hash('sha256',json_encode($r->getAttributes(),JSON_THROW_ON_ERROR));$s=app(\App\Services\CohortManagement::class);$cap=app(\App\Services\CohortCapacity::class);$ind=[];foreach(['courses','organizations','organization_licenses','organization_seats','payments','installments','cohort_installments','lesson_progress','assessment_attempts','learning_reward_events','course_certificates','consultation_grants']as$t){$ind[$t]=hash('sha256',json_encode(\Illuminate\Support\Facades\DB::table($t)->orderBy('id')->get()->all(),JSON_THROW_ON_ERROR));}echo json_encode(['course_id'=>\App\Models\Course::sole()->id,'cohorts'=>\App\Models\Cohort::orderBy('id')->get()->map(function($c)use($hash,$s,$cap){$root=\App\Models\CohortManagementState::where('cohort_id',$c->id)->first();return ['id'=>$c->id,'source'=>$s->source($c),'fingerprint'=>$s->fingerprint($c),'hash'=>$hash($c),'billing_revision'=>$c->billing_revision,'installment_enabled'=>$c->installment_enabled,'manual_payment_enabled'=>$c->manual_payment_enabled,'occupied'=>$cap->occupied($c),'reserved'=>$cap->reserved($c),'available'=>$cap->available($c),'revision'=>$root?->revision??0,'state_hash'=>$root?$hash($root):null,'changes'=>$root?$root->changes()->orderBy('number')->get()->map(fn($r)=>['number'=>$r->number,'hash'=>$hash($r),'history'=>$s->history($root,$r)])->all():[]];})->all(),'contracts'=>\App\Models\Enrollment::with('user')->orderBy('id')->get()->map(fn($e)=>['id'=>$e->id,'cohort_id'=>$e->cohort_id,'phone'=>$e->user->phone,'amount'=>$e->amount,'status'=>$e->status,'hash'=>$hash($e)])->all(),'audit_hash'=>hash('sha256',json_encode(\App\Models\AuditEvent::where(fn($q)=>$q->where('action','like','cohort.management_%')->orWhere('action','enrollment.created'))->orderBy('id')->get()->map($hash)->all(),JSON_THROW_ON_ERROR)),'independent'=>$ind],JSON_THROW_ON_ERROR);`;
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
    const checkpoint = "/tmp/kardorost-phase105-browser-create-request.json";
    const legacyTitle = "نوبت قبلی ویرایش‌شده صرفاً آزمایشی۱۰۵";
    const createTitle = "نوبت ساخت صرفاً آزمایشی۱۰۵";
    const finalTitle =
        'نوبت نهایی صرفاً آزمایشی۱۰۵ <img src=x onerror="window.cohortXss=1">';
    let current = state();
    const initial = current;
    const legacy = () =>
        current.cohorts.find((c) => c.id === config.initial_legacy_id);
    const added = () =>
        current.cohorts.find((c) => c.id !== config.initial_legacy_id);
    const readonly = legacy().revision === 1 && added()?.revision === 5;
    const list = "/admin/courses/" + current.course_id + "/cohorts";
    const edit = (id) => "/admin/cohorts/" + id + "/edit";
    console.log(
        "Cohort source revisions: " +
            current.cohorts.map((c) => c.revision).join(","),
    );
    assert.deepEqual(current.independent, config.independent);
    async function jsonRequest(method, path, payload) {
        lease();
        return evaluate(
            `(async()=>{const r=await fetch(${JSON.stringify(path)},{method:${JSON.stringify(method)},headers:{Accept:'application/json','Content-Type':'application/json','X-CSRF-TOKEN':document.querySelector('meta[name=csrf-token]').content},body:JSON.stringify(${JSON.stringify(payload)})});await r.text();return r.status})()`,
        );
    }
    function localFields(c) {
        return {
            title: c.source.title,
            format: c.source.format,
            capacity: c.source.capacity,
            starts_at: c.source.starts_at ? config.starts_local : null,
            registration_open: c.source.registration_open,
        };
    }
    async function save(id, fields) {
        const before = state(),
            old = before.cohorts.find((c) => c.id === id);
        await login("admin");
        await goto(edit(id));
        assert.deepEqual(
            state(),
            before,
            "Editor GET does not create state/history",
        );
        for (const [key, value] of Object.entries(fields)) {
            if (key === "registration_open") {
                if (
                    (await evaluate(
                        "document.querySelector('[name=cohort_registration_open]').checked",
                    )) !== value
                )
                    await click("[name=cohort_registration_open]");
            } else await fill("[name=cohort_" + key + "]", value);
        }
        assert(
            await evaluate(
                "document.querySelector('[data-cohort-edit] button.btn.primary').disabled",
            ),
        );
        await click("[name=cohort_reviewed]");
        await submit("[data-cohort-edit]");
        await until(
            "!document.querySelector('[name=cohort_reviewed]').checked",
        );
        await networkIdle();
        current = state();
        const fresh = current.cohorts.find((c) => c.id === id);
        assert.equal(fresh.revision, old.revision + 1);
        assert.deepEqual(
            current.contracts,
            before.contracts,
            "Editing cohort metadata cannot change enrollment bytes",
        );
        assert.deepEqual(current.independent, config.independent);
        assert.deepEqual(fresh.changes.slice(0, -1), old.changes);
        assert.equal(fresh.billing_revision, old.billing_revision);
        assert.equal(fresh.installment_enabled, old.installment_enabled);
        assert.equal(fresh.manual_payment_enabled, old.manual_payment_enabled);
        for (const c of before.cohorts.filter((c) => c.id !== id))
            assert.deepEqual(
                current.cohorts.find((x) => x.id === c.id),
                c,
                "Other cohort unchanged",
            );
    }
    if (
        !readonly &&
        !current.contracts.some(
            (e) => e.phone === process.env.BROWSER_STUDENT_PHONE,
        )
    ) {
        await login("student");
        await goto("/courses");
        await until("!!document.querySelector('.cohort-option button')");
        await click(".cohort-option button");
        await until("location.pathname==='/learning'");
        await networkIdle();
        current = state();
        assert.equal(current.contracts[0].cohort_id, config.initial_legacy_id);
        assert.equal(current.contracts[0].status, "active");
    }
    if (legacy().revision === 0) {
        await login("admin");
        await goto(edit(config.initial_legacy_id));
        assert.equal(legacy().occupied, 1);
        assert.equal(legacy().reserved, 2);
        const before = state();
        assert.equal(
            await jsonRequest("PATCH", "/admin/cohorts/" + legacy().id, {
                revision: 0,
                fingerprint: legacy().fingerprint,
                definition: { ...localFields(legacy()), capacity: 2 },
                reviewed: true,
            }),
            422,
        );
        assert.deepEqual(state(), before);
        await save(legacy().id, {
            title: legacyTitle,
            capacity: "3",
            registration_open: false,
        });
        assert.equal(legacy().available, 0);
        const owner = current.contracts.find(
            (e) => e.phone === process.env.BROWSER_STUDENT_PHONE,
        );
        await login("student");
        await goto("/learning/" + owner.id);
        assert(await evaluate("!!document.querySelector('main')"));
        assert.deepEqual(state(), current);
    }
    if (!added()) {
        await login("admin");
        await goto("/admin/courses");
        await responsive();
        await goto(list);
        await click("[data-cohort-create-section] summary");
        await fill("[name=cohort_title]", createTitle);
        await fill("[name=cohort_capacity]", "2");
        const parts = Object.fromEntries(
            new Intl.DateTimeFormat("en-US-u-ca-persian", {
                timeZone: "Asia/Tehran",
                year: "numeric",
                month: "numeric",
                day: "numeric",
            })
                .formatToParts(new Date(config.starts_utc))
                .map((p) => [p.type, p.value]),
        );
        await fill('[aria-label="سال شروع نوبت"]', parts.year);
        await fill('[aria-label="ماه شروع نوبت"]', parts.month);
        await fill('[aria-label="روز شروع نوبت"]', parts.day);
        await until(
            "!document.querySelector('[name=cohort_start_time]').disabled",
        );
        await fill("[name=cohort_start_time]", "10:15:42");
        const requestKey = await evaluate(
            "document.querySelector('[name=request_key]').value",
        );
        const request = {
            request_key: requestKey,
            definition: {
                title: createTitle,
                format: "hybrid",
                capacity: 2,
                starts_at: config.starts_local,
                registration_open: false,
            },
            reviewed: true,
        };
        lease();
        await writeFile(checkpoint, JSON.stringify(request), { mode: 0o600 });
        await click("[name=cohort_reviewed]");
        await submit("[data-cohort-create]");
        await until("!!document.querySelector('[data-cohort-edit]')");
        await networkIdle();
        current = state();
        assert.equal(current.cohorts.length, 2);
        assert.equal(added().revision, 1);
        assert.equal(added().source.starts_at, config.starts_utc);
        assert.equal(added().installment_enabled, false);
        assert.equal(added().manual_payment_enabled, false);
    }
    await login("admin");
    await goto(edit(added().id));
    const request = JSON.parse(readFileSync(checkpoint, "utf8"));
    const beforeReplay = state();
    assert.equal(await jsonRequest("POST", list, request), 200);
    assert.deepEqual(
        state(),
        beforeReplay,
        "Exact request replay does not duplicate cohort/history/audit",
    );
    assert.equal(
        await jsonRequest("POST", list, {
            ...request,
            definition: { ...request.definition, capacity: 3 },
        }),
        422,
    );
    assert.deepEqual(state(), beforeReplay);
    if (added().revision === 1) {
        await save(added().id, {
            title: finalTitle,
            format: "recorded",
            capacity: "4",
            registration_open: true,
        });
    }
    if (added().revision === 2) {
        if (
            !current.contracts.some(
                (e) => e.phone === process.env.BROWSER_PEER_PHONE,
            )
        ) {
            await login("student", process.env.BROWSER_PEER_PHONE);
            await goto("/courses");
            await until(
                "document.querySelectorAll('.cohort-option button').length===1",
            );
            await click(".cohort-option button");
            await until("location.pathname==='/learning'");
            await networkIdle();
            current = state();
            assert.equal(current.contracts[1].cohort_id, added().id);
        }
        await save(added().id, { capacity: "1" });
        assert.equal(added().available, 0);
    }
    if (added().revision === 3) {
        await login("student");
        await goto("/courses");
        const beforeFull = state();
        await click(".cohort-option button");
        await until(
            "Array.from(document.querySelectorAll('.error')).some(el=>el.textContent.includes('ظرفیت'))",
        );
        assert.deepEqual(state(), beforeFull);
        await save(added().id, { registration_open: false });
    }
    if (added().revision === 4) {
        await login("student", process.env.BROWSER_PEER_PHONE);
        await goto("/courses");
        assert.equal(
            await evaluate(
                "document.querySelectorAll('.cohort-option button').length",
            ),
            0,
        );
        const peer = current.contracts.find(
            (e) => e.phone === process.env.BROWSER_PEER_PHONE,
        );
        await goto("/learning/" + peer.id);
        assert(await evaluate("!!document.querySelector('main')"));
        assert.deepEqual(state(), current);
        await save(added().id, { registration_open: true });
    }
    assert.equal(legacy().revision, 1);
    assert.equal(legacy().source.capacity, 3);
    assert.equal(legacy().source.registration_open, false);
    assert.equal(legacy().reserved, 2);
    assert.equal(legacy().occupied, 1);
    assert.equal(added().revision, 5);
    assert.equal(added().source.capacity, 1);
    assert.equal(added().source.registration_open, true);
    assert.equal(added().source.starts_at, config.starts_utc);
    assert.equal(added().source.title, finalTitle);
    assert.equal(added().occupied, 1);
    assert.equal(added().available, 0);
    assert(current.cohorts.every((c) => c.changes.every((h) => h.history)));
    assert.equal(current.contracts.length, 2);
    assert(
        current.contracts.every((e) => e.status === "active" && e.amount === 0),
    );
    assert.deepEqual(current.independent, config.independent);
    const completed = current;
    await login("admin");
    await goto(list);
    await responsive();
    await goto(edit(added().id) + "?change=1");
    await responsive();
    assert(
        await evaluate(
            "document.querySelector('[data-cohort-history]').textContent.includes('پیش از ساخت، این نوبت وجود نداشت')",
        ),
    );
    await screenshot(
        "/tmp/kardorost-phase105-cohort-editor-mobile.png",
        true,
        "[data-cohort-current]",
    );
    assert.equal(
        await jsonRequest("PATCH", "/admin/cohorts/" + added().id, {
            revision: 0,
            fingerprint: "0".repeat(64),
            definition: { ...request.definition, title: finalTitle },
            reviewed: true,
        }),
        422,
    );
    await goto("/catalog/software-cohort-management105");
    await responsive();
    assert.equal(
        await evaluate("document.querySelectorAll('.public-cohort').length"),
        1,
    );
    assert(
        await evaluate(
            `document.body.textContent.includes(${JSON.stringify(finalTitle)})`,
        ),
    );
    assert.equal(
        await evaluate(
            "document.querySelector('.public-cohort img')===null && !window.cohortXss",
        ),
        true,
    );
    assert.equal(
        await evaluate(
            `document.body.textContent.includes(${JSON.stringify(legacyTitle)})`,
        ),
        false,
    );
    const time = await evaluate(
        "document.querySelector('.public-cohort time').getAttribute('datetime')",
    );
    assert.equal(
        new Date(time).getTime(),
        new Date(config.starts_utc).getTime(),
    );
    await screenshot(
        "/tmp/kardorost-phase105-public-cohort-mobile.png",
        true,
        ".public-prose",
    );
    for (const [role, phone] of [
        ["student", process.env.BROWSER_STUDENT_PHONE],
        ["coach", process.env.BROWSER_COACH_PHONE],
        ["organization", process.env.BROWSER_ORGANIZATION_PHONE],
    ]) {
        await login(role, phone);
        assert.equal(await status(list), 403);
        assert.equal(await status(edit(added().id) + "?change=1"), 403);
        assert.equal(await jsonRequest("POST", list, request), 403);
        assert.equal(
            await jsonRequest("PATCH", "/admin/cohorts/" + added().id, {
                revision: 5,
                reviewed: true,
            }),
            403,
        );
    }
    assert.deepEqual(
        state(),
        completed,
        "Completed checks preserve all cohort/history/source/enrollment/audit bytes and independent tables",
    );
    if (readonly)
        assert.deepEqual(
            completed,
            initial,
            "Completed replay does not create, change capacity, reopen or shift an existing date",
        );
    assert.deepEqual(externalRequests, []);
    assert.deepEqual(exceptions, []);
    console.log(
        JSON.stringify({
            result: "passed",
            mode: readonly
                ? "completed_read_only"
                : "positive_and_completed_read_only",
            cohorts: 2,
            legacy_revision: 1,
            new_revision: 5,
            encrypted_history_rows: 6,
            idempotent_create: true,
            changed_payload_422: true,
            capacity_below_personal_and_reserved_organization_commitment_422: true,
            unused_synthetic_license_seats_preserved: 2,
            free_active_enrollments: 2,
            new_full_cohort_refuses_extra_enrollment: true,
            exact_tehran_jalali_start_roundtrip: true,
            actual_sales_funds_sessions: false,
            independent_hashes_unchanged: 12,
            other_roles_403: 3,
            stale_revision_422: true,
            external_requests: 0,
            widths: [320, 390, 768, 1440],
        }),
    );
} finally {
    socket.close();
    await fetch("http://127.0.0.1:9222/json/close/" + target.id);
}
