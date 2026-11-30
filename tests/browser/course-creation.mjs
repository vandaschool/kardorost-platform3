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
    new URL(base).port === "8057" &&
        process.env.DB_DATABASE ===
            "/tmp/kardorost-course-creation108-browser.sqlite" &&
        process.env.BROWSER_PHP_BINARY,
    "Owned five-user course-creation108 fixture only",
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

try {
    const config = JSON.parse(
        readFileSync("/tmp/kardorost-phase108-browser-config.json", "utf8"),
    );
    const code = String.raw`require 'vendor/autoload.php';$app=require 'bootstrap/app.php';$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();if(\App\Models\User::count()!==5||\App\Models\User::where('name','like','بررسی ساخت دوره صرفاً آزمایشی %')->count()!==5||\App\Models\Course::count()>2||\App\Models\Cohort::count()>2||\App\Models\CourseCreationRequest::count()>2||\App\Models\Organization::exists()||\App\Models\Payment::exists()||\App\Models\Enrollment::exists()){throw new RuntimeException('Only owned course108 fixture');}$hash=fn($r)=>hash('sha256',json_encode($r->getAttributes(),JSON_THROW_ON_ERROR));$catalog=app(\App\Services\CourseCatalogManagement::class);$cohorts=app(\App\Services\CohortManagement::class);$ind=[];foreach(['organizations','organization_licenses','organization_seats','organization_invoices','organization_payment_allocations','payments','payment_allocations','installments','cohort_installments','enrollments','lesson_progress','assessment_attempts','learning_reward_events','course_certificates','consultation_grants']as$t){$ind[$t]=hash('sha256',json_encode(\Illuminate\Support\Facades\DB::table($t)->orderBy('id')->get()->all(),JSON_THROW_ON_ERROR));}echo json_encode(['courses'=>\App\Models\Course::orderBy('id')->get()->map(function($c)use($hash,$catalog){$r=\App\Models\CourseCatalogState::where('course_id',$c->id)->first();return ['id'=>$c->id,'source'=>$catalog->source($c),'hash'=>$hash($c),'coach_id'=>$c->coach_id,'revision'=>$r?->revision??0,'state_hash'=>$r?$hash($r):null,'changes'=>$r?$r->changes()->orderBy('number')->get()->map(fn($h)=>['number'=>$h->number,'hash'=>$hash($h),'history'=>$catalog->history($r,$h)])->all():[]];})->all(),'cohorts'=>\App\Models\Cohort::orderBy('id')->get()->map(function($c)use($hash,$cohorts){$r=\App\Models\CohortManagementState::where('cohort_id',$c->id)->first();return ['id'=>$c->id,'source'=>$cohorts->source($c),'hash'=>$hash($c),'revision'=>$r?->revision??0,'state_hash'=>$r?$hash($r):null,'installment_enabled'=>$c->installment_enabled,'manual_payment_enabled'=>$c->manual_payment_enabled,'billing_revision'=>$c->billing_revision,'changes'=>$r?$r->changes()->orderBy('number')->get()->map(fn($h)=>['number'=>$h->number,'hash'=>$hash($h),'history'=>$cohorts->history($r,$h)])->all():[]];})->all(),'ledger'=>\App\Models\CourseCreationRequest::orderBy('id')->get()->map(fn($r)=>['course_id'=>$r->course_id,'initial_cohort_id'=>$r->initial_cohort_id,'actor_id'=>$r->actor_id,'hash'=>$hash($r)])->all(),'audit_hash'=>hash('sha256',json_encode(\App\Models\AuditEvent::where(fn($q)=>$q->where('action','like','course.%')->orWhere('action','like','cohort.management_%'))->orderBy('id')->get()->map($hash)->all(),JSON_THROW_ON_ERROR)),'independent'=>$ind],JSON_THROW_ON_ERROR);`;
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
        current.courses.length === 2 &&
        current.courses[0].revision === 1 &&
        current.cohorts[0].revision === 1;
    const checkpoint = "/tmp/kardorost-phase108-browser-requests.json";
    let requests = current.courses.length
        ? JSON.parse(readFileSync(checkpoint, "utf8"))
        : [];
    const firstTitle =
        'دوره ساخت صرفاً آزمایشی۱۰۸ <img src=x onerror="window.courseCreateXss=1">';
    const finalTitle =
        'دوره نهایی صرفاً آزمایشی۱۰۸ <img src=x onerror="window.courseCreateXss=1">';
    const description =
        "تنها بررسی نرم‌افزار؛ هیچ آموزش، فروش، وجه، مدرس یا اعتبار رسمی واقعی در این داده‌ها وجود ندارد.";
    async function request(payload) {
        lease();
        return evaluate(
            `(async()=>{const r=await fetch('/admin/courses',{method:'POST',headers:{Accept:'application/json','Content-Type':'application/json','X-CSRF-TOKEN':document.querySelector('meta[name=csrf-token]').content},body:JSON.stringify(${JSON.stringify(payload)})});await r.text();return r.status})()`,
        );
    }
    async function create(title, price, capacity, format, stage) {
        const before = state();
        if (await evaluate("location.pathname!=='/admin/courses'"))
            await goto("/admin/courses");
        await click(".page-intro button");
        await until("!!document.querySelector('[data-course-create]')");
        const key = await evaluate(
            "document.querySelector('[data-course-create] [name=request_key]').value",
        );
        assert(
            !requests.some((r) => r.request_key === key),
            "Successful same-page form must get a new UUID",
        );
        for (const [name, value] of Object.entries({
            title,
            description,
            price: String(price),
            capacity: String(capacity),
            format,
            stage: String(stage),
        }))
            await fill("[name=course_create_" + name + "]", value);
        assert(
            await evaluate(
                "document.querySelector('[data-course-create] button.btn.primary').disabled",
            ),
        );
        await click("[name=course_create_reviewed]");
        await fill("[name=course_create_title]", title + " ");
        await until(
            "!document.querySelector('[name=course_create_reviewed]').checked",
        );
        await fill("[name=course_create_title]", title);
        await click("[name=course_create_reviewed]");
        await responsive();
        if (requests.length === 0)
            await screenshot(
                "/tmp/kardorost-phase108-create-course-mobile.png",
                false,
                "[data-course-create]",
            );
        const payload = {
            title,
            description,
            price,
            capacity,
            format,
            stage,
            is_published: false,
            request_key: key,
            reviewed: true,
        };
        requests.push(payload);
        lease();
        await writeFile(checkpoint, JSON.stringify(requests), { mode: 0o600 });
        await submit("[data-course-create]");
        await until("!document.querySelector('[data-course-create]')");
        await networkIdle();
        current = state();
        assert.equal(current.courses.length, before.courses.length + 1);
        assert.equal(current.cohorts.length, current.courses.length);
        assert.equal(current.ledger.length, current.courses.length);
        const c = current.courses.at(-1),
            b = current.cohorts.at(-1);
        assert.equal(c.source.price, price * 10);
        assert.equal(c.source.is_published, false);
        assert.equal(c.coach_id, null);
        assert.equal(b.source.capacity, capacity);
        assert.equal(b.source.format, format);
        assert.equal(b.source.registration_open, true);
        assert.equal(b.source.starts_at, null);
        assert.equal(b.installment_enabled, false);
        assert.equal(b.manual_payment_enabled, false);
        assert.equal(b.billing_revision, 0);
        assert.equal(c.revision, 0);
        assert.equal(b.revision, 0);
        assert.deepEqual(current.independent, config.independent);
    }
    console.log("Course creation count " + current.courses.length);
    await login("admin");
    if (current.courses.length === 0)
        await create(firstTitle, 100000, 5, "hybrid", 1);
    if (current.courses.length === 1)
        await create("دوره دوم صرفاً آزمایشی۱۰۸", 0, 3, "recorded", 2);
    assert.equal(requests.length, 2);
    assert.notEqual(requests[0].request_key, requests[1].request_key);
    await goto("/admin/courses");
    const before = state();
    assert.equal(await request(requests[0]), 200);
    assert.deepEqual(
        state(),
        before,
        "Exact creation replay creates no course cohort binding or audit",
    );
    assert.equal(await request({ ...requests[0], price: 99999 }), 422);
    assert.deepEqual(state(), before);
    assert.equal(await request({ ...requests[0], reviewed: false }), 422);
    assert.deepEqual(state(), before);
    const first = () => current.courses[0],
        cohort = () => current.cohorts[0];
    if (first().revision === 0) {
        assert(
            await evaluate(
                `document.body.textContent.includes(${JSON.stringify(firstTitle)})`,
            ),
        );
        assert(
            await evaluate(
                "!window.courseCreateXss && document.querySelector('.course-manage-card img')===null",
            ),
        );
        await goto("/admin/courses/" + first().id + "/edit");
        await fill("[name=catalog_title]", finalTitle);
        await fill("[name=catalog_price]", "80000");
        await click("[name=catalog_published]");
        await click("[data-catalog-price-review] input");
        await click("[name=catalog_reviewed]");
        await submit("[data-course-catalog-form]");
        await until(
            "!document.querySelector('[name=catalog_reviewed]').checked",
        );
        await networkIdle();
        current = state();
        assert.equal(first().revision, 1);
        assert.equal(first().source.price, 800000);
        assert.equal(first().source.is_published, true);
    }
    if (cohort().revision === 0) {
        await goto("/admin/cohorts/" + cohort().id + "/edit");
        await fill(
            "[name=cohort_title]",
            "نوبت نخست ویرایش‌شده صرفاً آزمایشی۱۰۸",
        );
        await fill("[name=cohort_capacity]", "2");
        await fill("[name=cohort_format]", "recorded");
        await click("[name=cohort_registration_open]");
        await click("[name=cohort_reviewed]");
        await submit("[data-cohort-edit]");
        await until(
            "!document.querySelector('[name=cohort_reviewed]').checked",
        );
        await networkIdle();
        current = state();
        assert.equal(cohort().revision, 1);
    }
    assert.equal(first().source.title, finalTitle);
    assert.equal(first().source.price, 800000);
    assert.equal(first().source.is_published, true);
    assert.equal(cohort().source.capacity, 2);
    assert.equal(cohort().source.format, "recorded");
    assert.equal(cohort().source.registration_open, false);
    assert(first().changes.every((c) => c.history));
    assert(cohort().changes.every((c) => c.history));
    assert.equal(current.courses[1].revision, 0);
    assert.equal(current.cohorts[1].revision, 0);
    assert.deepEqual(current.independent, config.independent);
    const completed = current;
    assert.equal(await request(requests[0]), 200);
    assert.deepEqual(
        state(),
        completed,
        "Creation retry cannot reprice or undo later catalogue and first-cohort edits",
    );
    await goto("/admin/courses");
    await responsive();
    await screenshot(
        "/tmp/kardorost-phase108-created-courses-mobile.png",
        true,
        "main",
    );
    await goto("/catalog/" + first().source.slug);
    await responsive();
    assert(
        await evaluate(
            `document.body.textContent.includes(${JSON.stringify(finalTitle)})`,
        ),
    );
    assert(
        await evaluate(
            "!window.courseCreateXss && document.querySelector('.public-prose img')===null",
        ),
    );
    assert.equal(
        await status("/catalog/" + current.courses[1].source.slug),
        404,
    );
    for (const [role, phone] of [
        ["student", process.env.BROWSER_STUDENT_PHONE],
        ["coach", process.env.BROWSER_COACH_PHONE],
        ["organization", process.env.BROWSER_ORGANIZATION_PHONE],
    ]) {
        await login(role, phone);
        assert.equal(await status("/admin/courses"), 403);
        assert.equal(await request(requests[0]), 403);
    }
    assert.deepEqual(state(), completed);
    if (readonly)
        assert.deepEqual(
            completed,
            initial,
            "Completed replay preserves every course cohort ledger history audit and independent table",
        );
    assert.deepEqual(externalRequests, []);
    assert.deepEqual(exceptions, []);
    console.log(
        JSON.stringify({
            result: "passed",
            mode: readonly
                ? "completed_read_only"
                : "positive_and_completed_read_only",
            courses: 2,
            initial_cohorts: 2,
            creation_ledgers: 2,
            first_catalogue_revision: 1,
            first_cohort_revision: 1,
            same_page_success_rotates_UUID: true,
            exact_retry_no_duplicate_rows: true,
            changed_price_or_review_false_422: true,
            toman_converted_once: true,
            retry_preserves_later_price_publication_capacity_format_and_closure: true,
            no_enabled_financial_methods_or_actual_sales_funds: true,
            source_history_ledger_audit_unchanged: true,
            independent_hashes: 15,
            roles_GET_POST_403: 3,
            external_requests: 0,
            viewports: [320, 390, 768, 1440],
        }),
    );
} finally {
    await send("Page.close");
    socket.close();
}
