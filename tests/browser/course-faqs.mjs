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
    new URL(base).port === "8052" &&
        process.env.DB_DATABASE ===
            "/tmp/kardorost-course-faq-browser.sqlite" &&
        process.env.BROWSER_PHP_BINARY,
    "Owned four-user FAQ fixture only",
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
async function screenshot(path, reload = true, focus = "[data-faq-current]") {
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
            "/tmp/kardorost-phase103-browser-initial-independent.json",
            "utf8",
        ),
    );
    const code = String.raw`require 'vendor/autoload.php';$app=require 'bootstrap/app.php';$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();if(\App\Models\User::count()!==4||\App\Models\User::where('name','like','بررسی پرسش متداول صرفاً آزمایشی %')->count()!==4||\App\Models\Course::count()!==1||\App\Models\Course::sole()->slug!=='software-course-faq103'||\App\Models\CourseFaq::count()>1||\App\Models\CourseFaqPublication::count()>2||\App\Models\CourseFaqWithdrawal::count()>1){throw new RuntimeException('Only the owned FAQ103 fixture.');}$faq=\App\Models\CourseFaq::first();$hash=fn($r)=>hash('sha256',json_encode($r->getAttributes(),JSON_THROW_ON_ERROR));$ind=[];foreach(['courses','cohorts','enrollments','installments','payments','payment_allocations','lesson_progress','assessment_attempts','learning_reward_events','course_certificates','consultation_grants']as$t){$ind[$t]=hash('sha256',json_encode(\Illuminate\Support\Facades\DB::table($t)->orderBy('id')->get()->all(),JSON_THROW_ON_ERROR));}echo json_encode(['course_id'=>\App\Models\Course::sole()->id,'faq'=>$faq?['revision'=>$faq->revision,'current_version'=>$faq->current_version,'available'=>$faq->available,'draft'=>app(\App\Services\CourseFaqs::class)->draft($faq),'hash'=>$hash($faq)]:null,'public'=>app(\App\Services\CourseFaqs::class)->publicItems(\App\Models\Course::sole()),'publications'=>\App\Models\CourseFaqPublication::orderBy('number')->get()->map(fn($r)=>['number'=>$r->number,'definition'=>$r->definition,'hash'=>$hash($r)])->all(),'withdrawals'=>\App\Models\CourseFaqWithdrawal::orderBy('id')->get()->map(fn($r)=>['revision'=>$r->faq_revision,'reason'=>$r->reason,'hash'=>$hash($r)])->all(),'audit_hash'=>hash('sha256',json_encode(\App\Models\AuditEvent::where('action','like','course_faq.%')->orderBy('id')->get()->map($hash)->all(),JSON_THROW_ON_ERROR)),'independent'=>$ind],JSON_THROW_ON_ERROR);`;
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
    async function post(url, payload) {
        lease();
        return evaluate(
            `(async()=>{const r=await fetch(${JSON.stringify(url)},{method:'POST',headers:{Accept:'application/json','Content-Type':'application/json','X-CSRF-TOKEN':document.querySelector('meta[name=csrf-token]').content},body:JSON.stringify(${JSON.stringify(payload)})});await r.text();return r.status})()`,
        );
    }
    const q1 = "پرسش عمومی صرفاً آزمایشی۱۰۳";
    const q2 = "پرسش دوم صرفاً آزمایشی۱۰۳";
    const a1 = 'پاسخ عمومی صرفاً آزمایشی <img src=x onerror="window.faqXss=1">';
    const a2 = "پاسخ دوم صرفاً آزمایشی\nبدون اطلاعات واقعی دوره";
    const nextAnswer = "پاسخ ویرایش‌شده نسخه دوم صرفاً آزمایشی";
    const privateQuestion = "پرسش خصوصی پایانی۱۰۳";
    const privateAnswer = "پاسخ خصوصی پایانی۱۰۳";
    const closeReason = "دلیل خصوصی بستن نمایش صرفاً آزمایشی۱۰۳";
    let current = state();
    assert.deepEqual(current.independent, initialIndependent);
    const initial = current;
    const readonly = current.faq?.revision === 7;
    const path = "/admin/course-faqs/" + current.course_id;
    console.log("FAQ source revision: " + (current.faq?.revision ?? 0));
    await login("admin");
    await goto("/admin/course-faqs");
    await responsive();
    await goto(path);
    await until("!!document.querySelector('[data-faq-draft]')");
    assert.deepEqual(
        state(),
        current,
        "Staff GETs do not create or change FAQ",
    );
    if (!current.faq) {
        for (let i = 0; i < 2; i++) {
            await click("[data-faq-add]");
            await fill("[name=question_" + i + "]", i === 0 ? q1 : q2);
            await fill("[name=answer_" + i + "]", i === 0 ? a1 : a2);
        }
        assert(
            await evaluate(
                "document.querySelector('[data-faq-publish] button').disabled",
            ),
        );
        await submit("[data-faq-draft]");
        await until(
            "document.querySelector('[data-faq-saved]').innerText.includes('پرسش عمومی صرفاً آزمایشی۱۰۳')",
        );
        current = state();
        assert.equal(current.faq.revision, 1);
        assert.deepEqual(current.public, []);
    }
    if (current.faq.revision === 1) {
        await click("[data-faq-publish] input[type=checkbox]");
        await submit("[data-faq-publish]");
        await until("!!document.querySelector('[data-faq-current]')");
        current = state();
        assert.equal(current.faq.revision, 2);
        assert.equal(current.publications.length, 1);
    }
    const first = current.publications[0];
    if (current.faq.revision === 2) {
        await fill("[name=answer_1]", nextAnswer);
        await click("[data-faq-item] [data-faq-down]");
        assert.equal(
            await evaluate("document.querySelector('[name=question_0]').value"),
            q2,
        );
        assert(
            await evaluate(
                "document.querySelector('[data-faq-publish] button').disabled",
            ),
        );
        await submit("[data-faq-draft]");
        await until(
            "document.querySelector('[data-faq-saved]').textContent.includes('پاسخ ویرایش‌شده نسخه دوم')",
        );
        current = state();
        assert.equal(current.faq.revision, 3);
        assert.equal(current.public[0].question, q1);
        assert.deepEqual(current.publications[0], first);
    }
    if (current.faq.revision === 3) {
        await evaluate(
            "document.querySelectorAll('[data-faq-saved] details').forEach(el => el.open = true)",
        );
        await click("[data-faq-publish] input[type=checkbox]");
        await submit("[data-faq-publish]");
        await until(
            "document.querySelector('[data-faq-current]').innerText.includes('نسخه منتشرشده ۲')",
        );
        current = state();
        assert.equal(current.faq.revision, 4);
        assert.equal(current.public[0].question, q2);
        assert.equal(current.public[0].answer, nextAnswer);
    }
    if (current.faq.revision === 4) {
        await fill("[name=question_0]", privateQuestion);
        await fill("[name=answer_0]", privateAnswer);
        await submit("[data-faq-draft]");
        await until(
            "document.querySelector('[data-faq-saved]').innerText.includes('پرسش خصوصی پایانی۱۰۳')",
        );
        current = state();
        assert.equal(current.faq.revision, 5);
        assert.equal(current.public[0].question, q2);
    }
    if (current.faq.revision === 5) {
        await fill("[name=faq_reason]", closeReason);
        await submit("[data-faq-availability]");
        await until(
            "document.querySelector('[data-faq-current]').innerText.includes('نمایش این نسخه بسته است')",
        );
        current = state();
        assert.equal(current.faq.revision, 6);
        assert.deepEqual(current.public, []);
        await goto("/catalog/software-course-faq103");
        assert.equal(
            await evaluate(
                "document.querySelector('[data-public-course-faqs]')===null",
            ),
            true,
        );
        await goto(path);
    }
    if (current.faq.revision === 6) {
        assert(
            await evaluate(
                "document.querySelector('[data-faq-availability] button').disabled",
            ),
        );
        await click("[data-faq-availability] input[type=checkbox]");
        await submit("[data-faq-availability]");
        await until(
            "document.querySelector('[data-faq-current]').innerText.includes('نمایش باز است')",
        );
        current = state();
        assert.equal(current.faq.revision, 7);
    }
    assert.equal(current.publications.length, 2);
    assert.deepEqual(current.publications[0], first);
    assert.equal(current.faq.current_version, 2);
    assert.equal(current.faq.available, true);
    assert.equal(current.faq.draft[0].question, privateQuestion);
    assert.equal(current.withdrawals[0].reason, closeReason);
    assert.deepEqual(current.independent, initialIndependent);
    assert.deepEqual(current.public, [
        { question: q2, answer: nextAnswer },
        { question: q1, answer: a1 },
    ]);
    const completed = current;
    await goto(path + "?version=1");
    assert(await evaluate("document.body.innerText.includes('متن نسخه ۱')"));
    await responsive();
    await screenshot(
        "/tmp/kardorost-phase103-admin-faq-mobile.png",
        true,
        "[data-faq-current]",
    );
    assert.equal(
        await post(path + "/publish", { revision: 1, reviewed: true }),
        422,
    );
    assert.deepEqual(state(), completed);
    await goto("/catalog/software-course-faq103");
    await until(
        "document.querySelectorAll('[data-public-course-faq]').length===2",
    );
    assert.equal(
        await evaluate(
            "document.querySelector('[data-public-course-faq] summary').textContent",
        ),
        q2,
    );
    assert.equal(
        await evaluate(
            "document.querySelector('[data-public-course-faqs] img')===null && !window.faqXss",
        ),
        true,
    );
    for (const secret of [privateQuestion, privateAnswer, closeReason])
        assert.equal(
            await evaluate(
                `document.documentElement.outerHTML.includes(${JSON.stringify(secret)})`,
            ),
            false,
        );
    await click("[data-public-course-faq] summary");
    await click("[data-public-course-faq]:nth-of-type(2) summary");
    await responsive();
    await screenshot(
        "/tmp/kardorost-phase103-public-faq-mobile.png",
        false,
        "[data-public-course-faqs]",
    );
    for (const [role, phone] of [
        ["student", process.env.BROWSER_STUDENT_PHONE],
        ["coach", process.env.BROWSER_COACH_PHONE],
        ["organization", process.env.BROWSER_ORGANIZATION_PHONE],
    ]) {
        await login(role, phone);
        assert.equal(await status("/admin/course-faqs"), 403);
        assert.equal(await status(path), 403);
        for (const action of ["draft", "publish", "availability"])
            assert.equal(
                await post(path + "/" + action, {
                    revision: 7,
                    items: [],
                    reviewed: true,
                    available: false,
                    reason: "forged",
                }),
                403,
            );
    }
    assert.deepEqual(
        state(),
        completed,
        "Source, frozen editions, draft, withdrawals, audit and independent tables unchanged after completed read-only checks",
    );
    if (readonly)
        assert.deepEqual(
            completed,
            initial,
            "Completed replay performs no new FAQ mutation",
        );
    assert.deepEqual(externalRequests, []);
    assert.deepEqual(exceptions, []);
    console.log(
        JSON.stringify({
            result: "passed",
            mode: readonly
                ? "completed_read_only"
                : "positive_and_completed_read_only",
            publications: 2,
            private_draft_preserved: true,
            private_withdrawal_preserved: true,
            explicit_review: true,
            legacy_publication_immutable: true,
            independent_hashes_unchanged: 11,
            panels_403: 3,
            stale_revision_422: true,
            external_requests: 0,
            widths: [320, 390, 768, 1440],
            real_enrollment_payment_learning: false,
        }),
    );
} finally {
    socket.close();
    await fetch("http://127.0.0.1:9222/json/close/" + target.id);
}
