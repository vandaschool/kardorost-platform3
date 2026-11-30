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
    new URL(base).port === "8051" &&
        process.env.DB_DATABASE ===
            "/tmp/kardorost-installment-discount-browser.sqlite" &&
        process.env.BROWSER_PHP_BINARY,
    "Owned five-user installment-discount fixture only",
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

const coupon = "BROWSER-102";
const initialNonfinancial = JSON.parse(
    readFileSync(
        "/tmp/kardorost-phase102-browser-initial-nonfinancial.json",
        "utf8",
    ),
);
const code = String.raw`require 'vendor/autoload.php';$app=require 'bootstrap/app.php';$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();if(\App\Models\User::count()!==5||\App\Models\User::where('name','like','بررسی تخفیف اقساط صرفاً آزمایشی %')->count()!==5||\App\Models\Course::count()!==1||\App\Models\Course::sole()->slug!=='software-installment-discount102'||\App\Models\Cohort::count()!==2||\App\Models\CourseDiscountCode::count()>1||\App\Models\CourseDiscountVersion::count()>3||\App\Models\Enrollment::count()>1||\App\Models\EnrollmentDiscountRedemption::count()>1||\App\Models\Payment::count()>2||\App\Models\PaymentReceipt::count()>2){throw new RuntimeException('Only the isolated installment-discount fixture.');}$c=\App\Models\CourseDiscountCode::first();if($c&&($c->code!=='BROWSER-102'||$c->max_uses!==2||$c->per_user_limit!==1||$c->course_id!==\App\Models\Course::sole()->id)){throw new RuntimeException('Unknown coupon.');}$e=\App\Models\Enrollment::first();if($e&&($e->user->phone!=='989121234560'||$e->amount!==900000||$e->payment_plan!=='installments')){throw new RuntimeException('Unknown enrollment.');}$hash=fn($r)=>hash('sha256',json_encode($r->getAttributes(),JSON_THROW_ON_ERROR));$non=[];foreach(['courses','cohorts','cohort_installments','course_surveys','survey_responses','lesson_progress','learning_reward_events','certificate_requests','course_certificates','consultation_grants']as$t){$non[$t]=hash('sha256',json_encode(\Illuminate\Support\Facades\DB::table($t)->orderBy('id')->get()->all(),JSON_THROW_ON_ERROR));}$r=\App\Models\EnrollmentDiscountRedemption::first();$invoices=$e?$e->installments()->get()->map(fn($i)=>['id'=>$i->id,'sequence'=>(int)$i->sequence,'amount'=>$i->amount,'due_date'=>$i->due_date->toDateString(),'paid'=>$i->paid_at!==null,'hash'=>$hash($i)])->all():[];echo json_encode(['course_id'=>\App\Models\Course::sole()->id,'cohort_ids'=>\App\Models\Cohort::orderBy('id')->pluck('id')->all(),'code'=>$c?['id'=>$c->id,'revision'=>$c->revision,'enabled'=>$c->enabled,'current_version'=>$c->current_version,'draft'=>$c->draft,'usage'=>app(\App\Services\CourseDiscounts::class)->usage($c),'hash'=>$hash($c)]:null,'versions'=>\App\Models\CourseDiscountVersion::orderBy('id')->get()->map(fn($v)=>['number'=>$v->number,'definition'=>$v->definition,'hash'=>$hash($v)])->all(),'enrollment'=>$e?['id'=>$e->id,'status'=>$e->status,'amount'=>$e->amount,'hash'=>$hash($e)]:null,'invoices'=>$invoices,'redemption'=>$r?['hash'=>$hash($r),'quote'=>$r->quote_definition]:null,'payments'=>\App\Models\Payment::orderBy('id')->get()->map(fn($p)=>['id'=>$p->id,'amount'=>$p->amount,'status'=>$p->status,'captured'=>$p->captured_at!==null,'hash'=>$hash($p)])->all(),'receipts'=>\App\Models\PaymentReceipt::orderBy('id')->get()->map(fn($r)=>['id'=>$r->id,'status'=>$r->status,'hash'=>$hash($r)])->all(),'allocation_count'=>\Illuminate\Support\Facades\DB::table('payment_allocations')->count(),'allocated'=> (int)\Illuminate\Support\Facades\DB::table('payment_allocations')->sum('amount'),'allocation_hash'=>hash('sha256',json_encode(\Illuminate\Support\Facades\DB::table('payment_allocations')->orderBy('id')->get()->all(),JSON_THROW_ON_ERROR)),'audit_hash'=>hash('sha256',json_encode(\App\Models\AuditEvent::where(function($q){$q->where('action','like','course_discount.%')->orWhere('action','like','enrollment.%')->orWhere('action','like','receipt.%')->orWhere('action','like','payment.%');})->orderBy('id')->get()->map($hash)->all(),JSON_THROW_ON_ERROR)),'non_financial'=>$non],JSON_THROW_ON_ERROR);`;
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
        s.code?.revision === 9 &&
        s.code.current_version === 3 &&
        !s.code.enabled &&
        s.code.draft.value === 300000 &&
        s.code.draft.payment_plans.join() === "full,installments" &&
        s.enrollment?.status === "active" &&
        s.payments.length === 2 &&
        s.payments.every((p) => p.status === "paid") &&
        s.receipts.length === 2 &&
        s.receipts.every((r) => r.status === "approved") &&
        s.allocated === 900000 &&
        s.allocation_count === 2
    );
}
async function check() {
    await networkIdle();
    assert.deepEqual(state().non_financial, initialNonfinancial);
}
async function plans(values) {
    for (const name of ["full", "installments"]) {
        const selector = "[name=discount_plan_" + name + "]";
        if (
            (await evaluate(
                `document.querySelector(${JSON.stringify(selector)}).checked`,
            )) !== values.includes(name)
        )
            await click(selector);
    }
}
async function draft(kind, value, values, revision) {
    await goto(edit());
    await fill("[name=discount_kind]", kind);
    await fill("[name=discount_value]", String(value));
    await plans(values);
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
async function preview(plan) {
    await goto("/courses");
    await evaluate(
        'document.querySelector("[data-discount-checkout]").open=true',
    );
    await fill(".cohort-checkout select", plan);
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
async function upload(number) {
    await login("student");
    await goto("/finance");
    await click(".receipt-upload button");
    await until('!!document.querySelector(".receipt-upload-form")');
    await fill(
        ".receipt-upload-form input[dir=ltr]",
        "BROWSER-INSTALLMENT-102-" + number,
    );
    const file =
            "/tmp/kardorost-installment-discount-receipt102-" + number + ".pdf",
        content =
            "%PDF-1.4\nSoftware-only installment102 receipt " +
            number +
            "; no actual funds or bank statement.";
    try {
        assert.equal(readFileSync(file, "utf8"), content);
    } catch (error) {
        if (error.code !== "ENOENT") throw error;
        lease();
        await writeFile(file, content);
    }
    const dom = await send("DOM.getDocument"),
        input = await send("DOM.querySelector", {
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
    assert.equal(
        state().receipts.length,
        number,
        await evaluate("document.body.innerText"),
    );
    assert.equal(state().receipts[number - 1].status, "pending");
}
async function approve(number, amount) {
    await login("admin");
    await goto("/admin/finance");
    await click(".receipt-review-card button");
    await until('!!document.querySelector(".receipt-review-card form")');
    await fill(
        ".receipt-review-card input[inputmode=numeric]",
        String(amount / 10),
    );
    await fill(
        ".receipt-review-card textarea",
        "رسید ساختگی بررسی نرم‌افزار اقساط۱۰۲، مرحله " +
            number +
            "؛ بدون وجه یا گردش بانکی واقعی",
    );
    await click(".receipt-review-card input[type=checkbox]");
    await submit(".receipt-review-card form");
    await check();
    assert.equal(state().receipts[number - 1].status, "approved");
    assert.equal(state().payments[number - 1].status, "paid");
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
            await fill("[name=discount_max_uses]", "2");
            await fill("[name=discount_per_user_limit]", "1");
            await submit("[data-discount-create]");
            await check();
            assert.equal(state().code.revision, 1);
        }
        if (state().code.revision === 1) {
            await login("admin");
            await goto(edit());
            assert(
                await evaluate(
                    'document.querySelector("[name=discount_plan_full]").checked',
                ),
            );
            assert.equal(
                await evaluate(
                    'document.querySelector("[name=discount_plan_installments]").checked',
                ),
                false,
            );
            await draft("fixed", 10000, ["full"], 2);
        }
        if (state().code.revision === 2) {
            await login("admin");
            await publish(3);
        }
        if (state().code.revision === 3) {
            await login("student");
            const before = state();
            await preview("full");
            await until('!!document.querySelector("[data-discount-quote]")');
            await fill(".cohort-checkout select", "installments");
            assert.equal(
                await evaluate(
                    'document.querySelector("[name=checkout_discount_code]").value',
                ),
                coupon.toLowerCase(),
            );
            assert.equal(
                await evaluate(
                    '!!document.querySelector("[data-discount-quote]")',
                ),
                false,
            );
            await click("[data-discount-preview]");
            await until(
                '!!document.querySelector("[data-discount-checkout] [role=alert]")',
            );
            assert.deepEqual(
                state(),
                before,
                "Unsupported-plan preview must not reserve or write audit",
            );
            await login("admin");
            await draft("fixed", 10000, ["installments"], 4);
        }
        if (state().code.revision === 4) {
            await login("admin");
            await publish(5);
        }
        if (!state().enrollment) {
            await login("student");
            const before = state();
            await preview("installments");
            await until(
                '!!document.querySelector("[data-discount-installments]")',
            );
            const text = await evaluate(
                'document.querySelector("[data-discount-installments]").textContent',
            );
            assert(text.includes("۳۶٬۰۰۰"));
            assert(text.includes("۵۴٬۰۰۰"));
            assert.deepEqual(
                state(),
                before,
                "Net schedule preview never writes a quote",
            );
            await responsive();
            await screenshot(
                "/tmp/kardorost-phase102-installment-checkout-mobile.png",
                false,
                "[data-discount-checkout]",
            );
            await click(".cohort-option button");
            await until("location.pathname==='/learning'");
            await check();
            assert.deepEqual(
                state().invoices.map((i) => i.amount),
                [360000, 540000],
            );
        }
        const frozen = state().redemption.hash,
            originalVersions = state().versions.map((v) => v.hash);
        if (state().code.revision === 5) {
            await login("admin");
            await draft("percent", 20, ["full"], 6);
        }
        if (state().code.revision === 6) {
            await login("admin");
            await publish(7);
        }
        if (state().code.revision === 7) {
            await login("student", process.env.BROWSER_PEER_PHONE);
            const before = state();
            await preview("full");
            await until('!!document.querySelector("[data-discount-quote]")');
            assert(
                (
                    await evaluate(
                        'document.querySelector("[data-discount-quote]").textContent',
                    )
                ).includes("۸۰٬۰۰۰"),
            );
            assert.deepEqual(state(), before);
            await login("admin");
            await goto(edit());
            await submit("[data-discount-availability]");
            await check();
            assert.equal(state().code.revision, 8);
        }
        if (state().code.revision === 8) {
            await login("admin");
            await draft("fixed", 30000, ["full", "installments"], 9);
        }
        await login("student");
        const before = state();
        await preview("installments");
        await until('!!document.querySelector("[data-discount-installments]")');
        assert(
            (
                await evaluate(
                    'document.querySelector("[data-discount-installments]").textContent',
                )
            ).includes("۳۶٬۰۰۰"),
        );
        assert.deepEqual(
            state(),
            before,
            "Current full-only closed edition must not rewrite the original installment quote",
        );
        if (state().receipts.length < 1) await upload(1);
        if (state().receipts[0].status === "pending") await approve(1, 360000);
        assert.equal(state().enrollment.status, "active");
        assert.equal(state().code.usage.total, 1);
        assert.equal(state().redemption.hash, frozen);
        if (state().receipts.length < 2) {
            assert.equal(state().allocated, 360000);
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
            await screenshot(
                "/tmp/kardorost-phase102-partial-payment-mobile.png",
                true,
                "[data-finance-discount]",
            );
            await upload(2);
        }
        if (state().receipts[1].status === "pending") await approve(2, 540000);
        assert.equal(state().redemption.hash, frozen);
        for (let i = 0; i < originalVersions.length; i++)
            assert.equal(state().versions[i].hash, originalVersions[i]);
        assert(complete(state()));
    }
    s = state();
    assert(complete(s));
    assert.equal(s.redemption.quote.schema, 2);
    assert.equal(s.redemption.quote.code_definition.schema, 2);
    assert.equal(s.redemption.quote.payment_plan, "installments");
    assert.deepEqual(s.redemption.quote.code_definition.terms.payment_plans, [
        "installments",
    ]);
    assert.deepEqual(
        s.redemption.quote.schedule.map((i) => i.amount),
        [360000, 540000],
    );
    assert.deepEqual(
        s.versions.map((v) => v.definition.terms.payment_plans),
        [["full"], ["installments"], ["full"]],
    );
    assert.deepEqual(
        s.payments.map((p) => p.amount),
        [360000, 540000],
    );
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
            'Array.from(document.querySelectorAll(".cohort-option button")).every(b=>!b.disabled)',
        ),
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
                revision: 9,
                reviewed: true,
            }),
            403,
        );
    }
    await login("admin");
    await goto(edit());
    await responsive();
    await screenshot(
        (process.env.BROWSER_ARTIFACT_PREFIX || "/tmp/kardorost-phase102") +
            "-admin-installment-discount-mobile.png",
        true,
        "[data-discount-selected]",
    );
    assert.equal(
        await jsonPost(edit() + "/publish", { revision: 5, reviewed: true }),
        422,
    );
    await check();
    await goto("/catalog/software-installment-discount102");
    assert(await evaluate("!!document.querySelector('.public-heading h1')"));
    assert(
        await evaluate(
            "document.querySelector('[data-public-course-faqs]') === null",
        ),
    );
    await responsive();
    assert.deepEqual(
        state(),
        final,
        "Readonly replay and denials must preserve all original installment money, dates, coupon sources, history and audit",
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
            code_versions: 3,
            frozen_quote_version: 2,
            explicit_installment_optin: true,
            plan_change_clears_preview_retains_code: true,
            frozen_net_installments: [360000, 540000],
            two_software_only_receipts_approved: true,
            actual_bank_or_funds: false,
            allocated_rials: 900000,
            allocation_count: 2,
            coupon_usage: 1,
            old_installment_quote_survives_new_full_only_edition_and_disable: true,
            nonfinancial_tables_unchanged: 10,
            viewports: [320, 390, 768, 1440],
            external_requests: 0,
        }),
    );
} finally {
    socket.close();
    await fetch("http://127.0.0.1:9222/json/close/" + target.id);
}
