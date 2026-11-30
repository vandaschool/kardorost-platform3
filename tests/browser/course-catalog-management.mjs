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
    new URL(base).port === "8053" &&
        process.env.DB_DATABASE ===
            "/tmp/kardorost-course-catalog-browser.sqlite" &&
        process.env.BROWSER_PHP_BINARY,
    "Owned six-user catalogue fixture only",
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
    focus = "[data-course-catalog-form]",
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
    const initialIndependent = JSON.parse(
        readFileSync(
            "/tmp/kardorost-phase104-browser-initial-independent.json",
            "utf8",
        ),
    );
    const code = String.raw`require 'vendor/autoload.php';$app=require 'bootstrap/app.php';$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();if(\App\Models\User::count()!==6||\App\Models\User::where('name','like','بررسی ویرایش دوره صرفاً آزمایشی %')->count()!==6||\App\Models\Course::count()!==1||\App\Models\Course::sole()->slug!=='software-course-catalog104'||\App\Models\Cohort::count()!==1||\App\Models\CourseCatalogState::count()>1||\App\Models\CourseCatalogChange::count()>4||\App\Models\Enrollment::count()>3||\App\Models\Payment::exists()){throw new RuntimeException('Only the owned catalogue104 fixture.');}$course=\App\Models\Course::sole();$root=\App\Models\CourseCatalogState::first();$hash=fn($r)=>hash('sha256',json_encode($r->getAttributes(),JSON_THROW_ON_ERROR));$ind=[];foreach(['cohorts','cohort_installments','payments','payment_allocations','lesson_progress','assessment_attempts','learning_reward_events','course_certificates','consultation_grants','course_faqs','course_reviews']as$t){$ind[$t]=hash('sha256',json_encode(\Illuminate\Support\Facades\DB::table($t)->orderBy('id')->get()->all(),JSON_THROW_ON_ERROR));}$enrollments=\App\Models\Enrollment::with('user')->orderBy('id')->get()->map(fn($r)=>['id'=>$r->id,'phone'=>$r->user->phone,'amount'=>$r->amount,'status'=>$r->status,'expires_at'=>$r->expires_at?->toIso8601String(),'valid_hold'=>$r->expires_at?->isFuture()??false,'hash'=>$hash($r),'invoices'=>$r->installments()->orderBy('id')->get()->map(fn($i)=>['id'=>$i->id,'amount'=>$i->amount,'hash'=>$hash($i)])->all()])->all();echo json_encode(['course'=>['id'=>$course->id,'title'=>$course->title,'description'=>$course->description,'price'=>$course->price,'is_published'=>$course->is_published,'slug'=>$course->slug,'coach_id'=>$course->coach_id,'hash'=>$hash($course)],'cohort_id'=>\App\Models\Cohort::sole()->id,'revision'=>$root?->revision??0,'state_hash'=>$root?$hash($root):null,'changes'=>\App\Models\CourseCatalogChange::orderBy('number')->get()->map(fn($r)=>['number'=>$r->number,'hash'=>$hash($r),'history'=>app(\App\Services\CourseCatalogManagement::class)->history($root,$r)])->all(),'contracts'=>$enrollments,'audit_hash'=>hash('sha256',json_encode(\App\Models\AuditEvent::whereIn('action',['course.catalog_updated','enrollment.created'])->orderBy('id')->get()->map($hash)->all(),JSON_THROW_ON_ERROR)),'independent'=>$ind],JSON_THROW_ON_ERROR);`;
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
    function contracts(s) {
        return s.contracts.map(({ valid_hold, ...row }) => row);
    }
    function stable(s) {
        const { contracts: rows, ...rest } = s;
        return { ...rest, contracts: contracts(s) };
    }
    const title = "دوره ویرایش‌شده صرفاً آزمایشی۱۰۴";
    const description =
        'توضیح عمومی صرفاً آزمایشی <img src=x onerror="window.catalogXss=1">';
    const privateTitle = "عنوان خصوصی دوره۱۰۴";
    const privateDescription = "توضیح خصوصی دوره۱۰۴";
    let current = state();
    const initial = current;
    const readonly = current.revision === 4;
    const edit = "/admin/courses/" + current.course.id + "/edit";
    const update = "/admin/courses/" + current.course.id;
    console.log("Catalogue source revision: " + current.revision);
    assert.deepEqual(current.independent, initialIndependent);
    async function jsonPatch(path, payload) {
        lease();
        return evaluate(
            `(async()=>{const r=await fetch(${JSON.stringify(path)},{method:'PATCH',headers:{Accept:'application/json','Content-Type':'application/json','X-CSRF-TOKEN':document.querySelector('meta[name=csrf-token]').content},body:JSON.stringify(${JSON.stringify(payload)})});await r.text();return r.status})()`,
        );
    }
    async function reserve(phone, expected) {
        const before = state();
        await login("student", phone);
        await goto("/courses");
        await until("!!document.querySelector('.cohort-option button')");
        const prior = before.contracts.find((r) => r.phone === phone);
        if (prior && prior.status === "pending_payment")
            assert(
                prior.valid_hold,
                "Refuse to renew/reprice an expired fixture hold",
            );
        await click(".cohort-option button");
        await until("location.pathname==='/learning'");
        await networkIdle();
        current = state();
        const row = current.contracts.find((r) => r.phone === phone);
        assert.equal(row.amount, expected);
        assert.deepEqual(current.independent, initialIndependent);
        if (prior)
            assert.deepEqual(
                stable(current),
                stable(before),
                "Reusing a valid frozen reservation must not change any catalogue, financial source or audit",
            );
    }
    async function save(fields, priceReview = false) {
        const before = state();
        await login("admin");
        await goto(edit);
        assert.deepEqual(
            stable(state()),
            stable(before),
            "Editor GET does not create/change history",
        );
        for (const [key, value] of Object.entries(fields)) {
            if (key === "published") {
                if (
                    (await evaluate(
                        "document.querySelector('[name=catalog_published]').checked",
                    )) !== value
                )
                    await click("[name=catalog_published]");
            } else await fill("[name=catalog_" + key + "]", value);
        }
        assert(
            await evaluate(
                "document.querySelector('[data-course-catalog-form] button').disabled",
            ),
        );
        if (priceReview) await click("[data-catalog-price-review] input");
        await click("[name=catalog_reviewed]");
        await until(
            "!document.querySelector('[data-course-catalog-form] button').disabled",
        );
        await submit("[data-course-catalog-form]");
        await until(
            "!document.querySelector('[name=catalog_reviewed]').checked",
        );
        await networkIdle();
        current = state();
        assert.equal(current.revision, before.revision + 1);
        assert.deepEqual(
            contracts(current),
            contracts(before),
            "Catalogue changes preserve all existing enrollment/invoice bytes",
        );
        assert.deepEqual(
            current.changes.slice(0, -1),
            before.changes,
            "Earlier encrypted edit rows remain immutable",
        );
        assert.deepEqual(current.independent, initialIndependent);
        assert.equal(current.course.coach_id, before.course.coach_id);
        assert.equal(current.course.slug, before.course.slug);
    }
    if (current.revision === 0) {
        if (
            !current.contracts.some(
                (r) => r.phone === process.env.BROWSER_STUDENT_PHONE,
            )
        )
            await reserve(process.env.BROWSER_STUDENT_PHONE, 0);
        assert.equal(current.contracts[0].status, "active");
        assert.deepEqual(current.contracts[0].invoices, []);
        await save({ title, description, stage: "2", price: "100000" }, true);
    }
    if (current.revision === 1) {
        if (
            !current.contracts.some(
                (r) => r.phone === process.env.BROWSER_PEER_PHONE,
            )
        )
            await reserve(process.env.BROWSER_PEER_PHONE, 1000000);
        await save({ price: "80000" }, true);
    }
    if (current.revision === 2) {
        await reserve(process.env.BROWSER_PEER_PHONE, 1000000);
        if (
            !current.contracts.some(
                (r) => r.phone === process.env.BROWSER_LAST_PHONE,
            )
        )
            await reserve(process.env.BROWSER_LAST_PHONE, 800000);
        await save({
            title: privateTitle,
            description: privateDescription,
            stage: "3",
            published: false,
        });
    }
    if (current.revision === 3) {
        await login("student");
        await goto("/courses");
        assert.equal(
            await evaluate(
                "document.querySelectorAll('.cohort-option button').length",
            ),
            0,
        );
        assert.equal(await status("/catalog/software-course-catalog104"), 404);
        const owner = current.contracts.find(
            (r) => r.phone === process.env.BROWSER_STUDENT_PHONE,
        );
        await goto("/learning/" + owner.id);
        assert(await evaluate("!!document.querySelector('main')"));
        assert.deepEqual(stable(state()), stable(current));
        await save({ title, description, stage: "2", published: true });
    }
    assert.equal(current.revision, 4);
    assert.equal(current.changes.length, 4);
    assert.equal(current.course.price, 800000);
    assert.equal(current.course.is_published, true);
    assert.equal(current.course.title, title);
    assert.deepEqual(
        current.contracts.map((r) => [
            r.amount,
            r.status,
            r.invoices.map((i) => i.amount),
        ]),
        [
            [0, "active", []],
            [1000000, "pending_payment", [1000000]],
            [800000, "pending_payment", [800000]],
        ],
    );
    assert(current.changes.every((c) => c.history));
    assert.equal(current.changes[2].history.after.title, privateTitle);
    assert.equal(current.changes[3].history.before.title, privateTitle);
    const completed = stable(current);
    await login("admin");
    await goto("/admin/courses");
    await responsive();
    assert(
        await evaluate(
            "!!document.querySelector('[data-course-catalog-edit]')",
        ),
    );
    await goto(edit + "?change=3");
    await responsive();
    assert(
        await evaluate(
            `document.querySelector('[data-course-catalog-history]').textContent.includes(${JSON.stringify(privateDescription)})`,
        ),
    );
    await screenshot(
        "/tmp/kardorost-phase104-course-editor-mobile.png",
        true,
        "[data-course-catalog-form]",
    );
    assert.equal(
        await jsonPatch(update, {
            revision: 0,
            fingerprint: "0".repeat(64),
            definition: {
                title,
                description,
                stage: 2,
                price: 80000,
                is_published: true,
            },
            reviewed: true,
        }),
        422,
    );
    await goto("/catalog/software-course-catalog104");
    await responsive();
    assert(
        await evaluate(
            `document.querySelector('.public-heading h1').textContent===${JSON.stringify(title)}`,
        ),
    );
    assert.equal(
        await evaluate(
            "document.querySelector('img[src=x]')===null && !window.catalogXss",
        ),
        true,
    );
    for (const secret of [privateTitle, privateDescription])
        assert.equal(
            await evaluate(
                `document.documentElement.outerHTML.includes(${JSON.stringify(secret)})`,
            ),
            false,
        );
    await screenshot(
        "/tmp/kardorost-phase104-public-course-mobile.png",
        true,
        ".public-heading",
    );
    await login("student", process.env.BROWSER_PEER_PHONE);
    await goto("/finance");
    await responsive();
    assert((await evaluate("document.body.innerText")).includes("۱۰۰٬۰۰۰"));
    await screenshot(
        "/tmp/kardorost-phase104-frozen-invoice-mobile.png",
        true,
        "main",
    );
    await login("student");
    const owner = current.contracts.find(
        (r) => r.phone === process.env.BROWSER_STUDENT_PHONE,
    );
    await goto("/learning/" + owner.id);
    await responsive();
    for (const [role, phone] of [
        ["student", process.env.BROWSER_STUDENT_PHONE],
        ["coach", process.env.BROWSER_COACH_PHONE],
        ["organization", process.env.BROWSER_ORGANIZATION_PHONE],
    ]) {
        await login(role, phone);
        assert.equal(await status(edit + "?change=3"), 403);
        assert.equal(
            await jsonPatch(update, { revision: 4, reviewed: true }),
            403,
        );
    }
    assert.deepEqual(
        stable(state()),
        completed,
        "Completed checks preserve actual source, history, enrollments, invoices, audit and independent hashes",
    );
    if (readonly)
        assert.deepEqual(
            completed,
            stable(initial),
            "Completed replay never reserves, renews or changes a deadline/source",
        );
    assert.deepEqual(externalRequests, []);
    assert.deepEqual(exceptions, []);
    console.log(
        JSON.stringify({
            result: "passed",
            mode: readonly
                ? "completed_read_only"
                : "positive_and_completed_read_only",
            changes: 4,
            encrypted_private_history: true,
            source_fingerprint_and_revision: true,
            price_acknowledgement: true,
            free_active_enrollment_preserved: true,
            frozen_hold_rials: 1000000,
            new_hold_rials: 800000,
            actual_payments: 0,
            independent_hashes_unchanged: 11,
            old_contracts_and_invoices_unchanged: true,
            roles_403: 3,
            stale_revision_422: true,
            external_requests: 0,
            widths: [320, 390, 768, 1440],
        }),
    );
} finally {
    socket.close();
    await fetch("http://127.0.0.1:9222/json/close/" + target.id);
}
