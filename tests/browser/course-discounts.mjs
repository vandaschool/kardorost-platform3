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
    new URL(base).port === "8050" &&
        process.env.DB_DATABASE ===
            "/tmp/kardorost-course-discount-browser.sqlite" &&
        process.env.BROWSER_PHP_BINARY,
    "Owned five-user course-discount fixture only",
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
    focus = "[data-discount-selected]",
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

const coupon = "BROWSER-101";
const initialNonfinancial = JSON.parse(
    readFileSync(
        "/tmp/kardorost-phase101-browser-initial-nonfinancial.json",
        "utf8",
    ),
);
const code = String.raw`require 'vendor/autoload.php';$app=require 'bootstrap/app.php';$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();if(\App\Models\User::count()!==5||\App\Models\User::where('name','like','بررسی تخفیف صرفاً آزمایشی %')->count()!==5||\App\Models\Course::count()!==1||\App\Models\Course::sole()->slug!=='software-course-discount101'||\App\Models\Cohort::count()!==2||\App\Models\CourseDiscountCode::count()>1||\App\Models\CourseDiscountVersion::count()>2||\App\Models\Enrollment::count()>1||\App\Models\EnrollmentDiscountRedemption::count()>1||\App\Models\Payment::count()>1||\App\Models\PaymentReceipt::count()>1){throw new RuntimeException('Only the isolated discount fixture.');}$c=\App\Models\CourseDiscountCode::first();if($c&&($c->code!=='BROWSER-101'||$c->max_uses!==1||$c->per_user_limit!==1||$c->course_id!==\App\Models\Course::sole()->id)){throw new RuntimeException('Unknown coupon source.');}$e=\App\Models\Enrollment::first();if($e&&($e->user->phone!=='989121234560'||$e->amount!==900000)){throw new RuntimeException('Unknown enrollment.');}$hash=fn($r)=>hash('sha256',json_encode($r->getAttributes(),JSON_THROW_ON_ERROR));$non=[];foreach(['courses','cohorts','course_surveys','survey_responses','lesson_progress','learning_reward_events','certificate_requests','course_certificates','consultation_grants']as$t){$non[$t]=hash('sha256',json_encode(\Illuminate\Support\Facades\DB::table($t)->orderBy('id')->get()->all(),JSON_THROW_ON_ERROR));}$redemption=\App\Models\EnrollmentDiscountRedemption::first();$payment=\App\Models\Payment::first();$receipt=\App\Models\PaymentReceipt::first();echo json_encode(['course_id'=>\App\Models\Course::sole()->id,'cohort_ids'=>\App\Models\Cohort::orderBy('id')->pluck('id')->all(),'code'=>$c?['id'=>$c->id,'revision'=>$c->revision,'enabled'=>$c->enabled,'current_version'=>$c->current_version,'draft'=>$c->draft,'usage'=>app(\App\Services\CourseDiscounts::class)->usage($c),'hash'=>$hash($c)]:null,'versions'=>\App\Models\CourseDiscountVersion::orderBy('id')->get()->map(fn($v)=>['number'=>$v->number,'definition'=>$v->definition,'hash'=>$hash($v)])->all(),'enrollment'=>$e?['id'=>$e->id,'status'=>$e->status,'amount'=>$e->amount,'hash'=>$hash($e)]:null,'installments_hash'=>hash('sha256',json_encode(\App\Models\Installment::orderBy('id')->get()->map($hash)->all(),JSON_THROW_ON_ERROR)),'redemption'=>$redemption?['hash'=>$hash($redemption),'quote'=>$redemption->quote_definition]:null,'payment'=>$payment?['id'=>$payment->id,'amount'=>$payment->amount,'status'=>$payment->status,'captured'=>$payment->captured_at!==null,'hash'=>$hash($payment)]:null,'receipt'=>$receipt?['id'=>$receipt->id,'status'=>$receipt->status,'hash'=>$hash($receipt)]:null,'allocation_count'=>\Illuminate\Support\Facades\DB::table('payment_allocations')->count(),'allocation_hash'=>hash('sha256',json_encode(\Illuminate\Support\Facades\DB::table('payment_allocations')->orderBy('id')->get()->all(),JSON_THROW_ON_ERROR)),'audit_hash'=>hash('sha256',json_encode(\App\Models\AuditEvent::where(function($q){$q->where('action','like','course_discount.%')->orWhere('action','like','enrollment.%')->orWhere('action','like','receipt.%')->orWhere('action','like','payment.%');})->orderBy('id')->get()->map($hash)->all(),JSON_THROW_ON_ERROR)),'non_financial'=>$non],JSON_THROW_ON_ERROR);`;
function state() {
    return JSON.parse(
        execFileSync(process.env.BROWSER_PHP_BINARY, ["-r", code], {
            encoding: "utf8",
            env: {
                ...process.env,
                DB_CONNECTION: "sqlite",
                SMS_DRIVER: "disabled",
                ZIBAL_ENABLED: "false",
            },
        }),
    );
}
function edit() {
    return "/admin/course-discounts/" + state().code.id;
}
function complete(s) {
    return (
        s.code?.revision === 8 &&
        s.code.current_version === 2 &&
        s.code.enabled &&
        s.code.draft.kind === "fixed" &&
        s.code.draft.value === 300000 &&
        s.enrollment?.status === "active" &&
        s.payment?.status === "paid" &&
        s.receipt?.status === "approved" &&
        s.allocation_count === 1
    );
}
async function check() {
    await networkIdle();
    assert.deepEqual(state().non_financial, initialNonfinancial);
}
async function draft(kind, value, revision) {
    await goto(edit());
    await fill("[name=discount_kind]", kind);
    await fill("[name=discount_value]", String(value));
    await submit("[data-discount-draft]");
    await check();
    assert.equal(
        state().code.revision,
        revision,
        await evaluate("document.body.innerText"),
    );
}
async function publish(revision) {
    await goto(edit());
    assert.equal(
        await evaluate(
            'document.querySelector("[name=discount_reviewed]").checked',
        ),
        false,
    );
    await click("[name=discount_reviewed]");
    await submit("[data-discount-publish]");
    await check();
    assert.equal(state().code.revision, revision);
}
async function availability(revision) {
    await goto(edit());
    await submit("[data-discount-availability]");
    await check();
    assert.equal(state().code.revision, revision);
}
async function preview() {
    await goto("/courses");
    await evaluate(
        'document.querySelector("[data-discount-checkout]").open=true',
    );
    await fill("[name=checkout_discount_code]", coupon.toLowerCase());
    await click("[data-discount-preview]");
    await networkIdle();
}
async function jsonPost(url, payload) {
    lease();
    return evaluate(
        `(async()=>{const r=await fetch(${JSON.stringify(url)},{method:'POST',headers:{Accept:'application/json','Content-Type':'application/json','X-CSRF-TOKEN':document.querySelector('meta[name=csrf-token]').content},body:JSON.stringify(${JSON.stringify(payload)})});await r.text();return r.status})()`,
    );
}
try {
    lease();
    let s = state();
    assert.deepEqual(s.non_financial, initialNonfinancial);
    const replay = complete(s);
    if (!replay) {
        if (!s.code) {
            await login("admin");
            await goto("/admin/course-discounts");
            await evaluate(
                'document.querySelector("[data-discount-create]").closest("details").open=true',
            );
            await fill("[name=discount_course]", String(s.course_id));
            await fill("[name=discount_code]", coupon);
            await fill("[name=discount_max_uses]", "1");
            await fill("[name=discount_per_user_limit]", "1");
            await submit("[data-discount-create]");
            await check();
            assert.equal(state().code.revision, 1);
        }
        if (state().code.revision === 1) {
            await login("admin");
            await draft("fixed", 10000, 2);
        }
        if (state().code.revision === 2) {
            await login("admin");
            await publish(3);
        }
        const originalPublication = state().versions[0].hash;
        if (!state().enrollment) {
            await login("student");
            const before = state();
            await preview();
            await until('!!document.querySelector("[data-discount-quote]")');
            assert(
                (
                    await evaluate(
                        'document.querySelector("[data-discount-quote]").textContent',
                    )
                ).includes("۹۰٬۰۰۰"),
            );
            assert.deepEqual(
                state(),
                before,
                "Preview never reserves quota or writes audit",
            );
            await responsive();
            await screenshot(
                "/tmp/kardorost-phase101-checkout-mobile.png",
                false,
                "[data-discount-checkout]",
            );
            await click(".cohort-option button");
            await until("location.pathname==='/learning'");
            await check();
            assert.equal(state().enrollment.amount, 900000);
            assert.equal(state().code.usage.total, 1);
        }
        const originalRedemption = state().redemption.hash;
        if (state().code.revision === 3) {
            await login("admin");
            await draft("percent", 20, 4);
        }
        if (state().code.revision === 4) {
            await login("admin");
            await publish(5);
        }
        if (state().code.revision === 5) {
            await login("admin");
            await availability(6);
        }
        if (state().code.revision === 6) {
            await login("student");
            const before = state();
            await preview();
            await until('!!document.querySelector("[data-discount-quote]")');
            assert(
                (
                    await evaluate(
                        'document.querySelector("[data-discount-quote]").textContent',
                    )
                ).includes("۹۰٬۰۰۰"),
            );
            assert.deepEqual(state(), before);
            await click(".cohort-option button");
            await until("location.pathname==='/learning'");
            await check();
            assert.deepEqual(
                state(),
                before,
                "Retry uses the original frozen quote without a new enrollment, source or audit",
            );
            await login("student", process.env.BROWSER_PEER_PHONE);
            await preview();
            await until(
                '!!document.querySelector("[data-discount-checkout] [role=alert]")',
            );
            assert.equal(
                await evaluate(
                    '!!document.querySelector("[data-discount-quote]")',
                ),
                false,
            );
            await login("admin");
            await availability(7);
        }
        if (state().code.revision === 7) {
            await login("student", process.env.BROWSER_PEER_PHONE);
            await preview();
            await until(
                '!!document.querySelector("[data-discount-checkout] [role=alert]")',
            );
            assert.equal(
                await evaluate(
                    '!!document.querySelector("[data-discount-quote]")',
                ),
                false,
            );
            await login("admin");
            await draft("fixed", 30000, 8);
        }
        assert.equal(state().versions[0].hash, originalPublication);
        assert.equal(state().redemption.hash, originalRedemption);
        await login("student");
        await goto("/finance");
        assert(
            (
                await evaluate(
                    'document.querySelector("[data-finance-discount]").textContent',
                )
            ).includes(coupon),
        );
        assert(
            (
                await evaluate(
                    'document.querySelector("[data-finance-discount]").textContent',
                )
            ).includes("۹۰٬۰۰۰"),
        );
        await responsive();
        await screenshot(
            "/tmp/kardorost-phase101-frozen-finance-mobile.png",
            true,
            "[data-finance-discount]",
        );
        if (!state().receipt) {
            await click(".receipt-upload button");
            await until('!!document.querySelector(".receipt-upload-form")');
            await fill(
                ".receipt-upload-form input[dir=ltr]",
                "BROWSER-COUPON-101",
            );
            const file = "/tmp/kardorost-course-discount-receipt101.pdf";
            const content =
                "%PDF-1.4\nSynthetic discount101 browser receipt only; no actual payment or bank statement.";
            try {
                assert.equal(readFileSync(file, "utf8"), content);
            } catch (error) {
                if (error.code !== "ENOENT") throw error;
                lease();
                await writeFile(file, content);
            }
            const dom = await send("DOM.getDocument");
            const input = await send("DOM.querySelector", {
                nodeId: dom.root.nodeId,
                selector: ".receipt-upload-form input[type=file]",
            });
            lease();
            await send("DOM.setFileInputFiles", {
                nodeId: input.nodeId,
                files: [file],
            });
            await submit(".receipt-upload-form");
            await check();
            assert.equal(state().receipt.status, "pending");
            assert.equal(state().allocation_count, 0);
        }
        if (state().receipt.status === "pending") {
            await login("admin");
            await goto("/admin/finance");
            await click(".receipt-review-card button");
            await until(
                '!!document.querySelector(".receipt-review-card form")',
            );
            await fill(
                ".receipt-review-card input[inputmode=numeric]",
                "90000",
            );
            await fill(
                ".receipt-review-card textarea",
                "بررسی نرم‌افزار با رسید ساختگی؛ بدون واریز و گردش بانکی واقعی۱۰۱",
            );
            await click(".receipt-review-card input[type=checkbox]");
            await submit(".receipt-review-card form");
            await check();
            assert.equal(state().receipt.status, "approved");
            assert.equal(state().payment.status, "paid");
            assert.equal(state().payment.amount, 900000);
            assert.equal(state().allocation_count, 1);
        }
        assert.equal(state().redemption.hash, originalRedemption);
        assert.equal(state().versions[0].hash, originalPublication);
        assert(complete(state()));
    }
    s = state();
    assert(complete(s));
    assert.equal(s.payment.amount, 900000);
    assert.equal(s.redemption.quote.discount_amount, 100000);
    assert.equal(s.redemption.quote.base_amount, 1000000);
    assert.equal(s.redemption.quote.final_amount, 900000);
    assert.equal(s.redemption.quote.code_definition.terms.kind, "fixed");
    assert.equal(s.versions[0].definition.terms.value, 100000);
    assert.equal(s.versions[1].definition.terms.kind, "percent");
    assert.equal(s.versions[1].definition.terms.value, 20);
    assert.equal(s.code.usage.total, 1);
    const final = state();
    await login("student");
    await goto("/finance");
    assert(
        (
            await evaluate(
                'document.querySelector("[data-finance-discount]").textContent',
            )
        ).includes("۹۰٬۰۰۰"),
    );
    await responsive();
    await login("student", process.env.BROWSER_PEER_PHONE);
    await goto("/courses");
    assert(
        await evaluate(
            "Array.from(document.querySelectorAll('.cohort-option button')).length===2 && Array.from(document.querySelectorAll('.cohort-option button')).every(button=>!button.disabled)",
        ),
        "Registration without a coupon must stay enabled for both cohorts",
    );
    await preview();
    await until(
        '!!document.querySelector("[data-discount-checkout] [role=alert]")',
    );
    assert(
        await evaluate(
            "document.querySelector('.cohort-option button').disabled",
        ),
        "An invalid entered code requires clearing or correction before signup",
    );
    await fill("[name=checkout_discount_code]", "");
    assert(
        await evaluate(
            "!document.querySelector('.cohort-option button').disabled",
        ),
        "Clearing an invalid coupon restores ordinary registration",
    );
    await goto("/finance");
    assert(!(await evaluate("document.body.innerText")).includes(coupon));
    for (const role of ["student", "coach", "organization"]) {
        await login(
            role,
            role === "student" ? process.env.BROWSER_PEER_PHONE : undefined,
        );
        await goto("/" + role);
        assert.equal(await status(edit()), 403);
        assert.equal(
            await jsonPost(edit() + "/publish", {
                revision: 8,
                reviewed: true,
            }),
            403,
        );
    }
    await login("admin");
    await goto(edit());
    await responsive();
    await screenshot(
        "/tmp/kardorost-phase101-admin-discount-mobile.png",
        true,
        "[data-discount-selected]",
    );
    assert.equal(
        await jsonPost(edit() + "/publish", { revision: 3, reviewed: true }),
        422,
    );
    await check();
    assert.deepEqual(
        state(),
        final,
        "Completed readonly replay must preserve all financial quotes, money, coupons, history, audit and nonfinancial data",
    );
    await goto("/catalog/software-course-discount101");
    assert(!(await evaluate("document.body.innerText")).includes(coupon));
    assert.equal(
        await evaluate(
            'document.querySelectorAll("[data-public-course-review]").length',
        ),
        0,
    );
    assert.deepEqual(externalRequests, []);
    assert.deepEqual(
        exceptions.filter((x) => !x.includes("403") && !x.includes("422")),
        [],
    );
    console.log(
        JSON.stringify({
            result: "passed",
            completed_readonly_replay: replay,
            coupon_versions: 2,
            private_draft_fixed_rials: 300000,
            frozen_quote_version: 1,
            original_rials: 1000000,
            discount_rials: 100000,
            final_rials: 900000,
            software_only_receipt_approved: true,
            actual_bank_or_gateway_used: false,
            allocation_count: 1,
            global_quota: 1,
            other_panels403: true,
            nonfinancial_unchanged: true,
            viewports: [320, 390, 768, 1440],
            external_requests: 0,
        }),
    );
} finally {
    socket.close();
    await fetch("http://127.0.0.1:9222/json/close/" + target.id);
}
