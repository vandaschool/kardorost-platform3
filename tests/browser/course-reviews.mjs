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
    new URL(base).port === "8048" &&
        process.env.DB_DATABASE ===
            "/tmp/kardorost-course-review-browser.sqlite" &&
        process.env.BROWSER_PHP_BINARY,
    "Owned five-user course-review fixture only",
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
    focus = "[data-course-review-draft]",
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

const publicPath = "/catalog/software-course-review99";
const definitions = [
    {
        display_name: "نام انتخابی صرفاً آزمایشی۹۹",
        rating: 4,
        body: "نظر عمومی صرفاً آزمایشی۹۹ <img src=x onerror=window.reviewXss=1>",
    },
    { display_name: "نام خصوصی میانی۹۹", rating: 1, body: "متن خصوصی میانی۹۹" },
    {
        display_name: "نام انتخابی نسخه دوم۹۹",
        rating: 2,
        body: "نظر عمومی تازه۹۹",
    },
    {
        display_name: "نام خصوصی پایانی۹۹",
        rating: 5,
        body: "متن خصوصی پایانی۹۹",
    },
];
const initialNonCMS = JSON.parse(
    readFileSync("/tmp/kardorost-phase99-browser-initial-nonCMS.json", "utf8"),
);
const code = String.raw`require 'vendor/autoload.php';$app=require 'bootstrap/app.php';$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();if(\App\Models\User::count()!==5||\App\Models\User::where('name','like','بررسی نظر صرفاً آزمایشی %')->count()!==5||\App\Models\Course::count()!==1||\App\Models\Course::sole()->slug!=='software-course-review99'||\App\Models\Cohort::count()!==1||\App\Models\CourseReview::count()>1||\App\Models\CourseReviewPublication::count()>2||\App\Models\CourseReviewSubmission::count()>3||\App\Models\CourseReviewWithdrawal::count()>2){throw new RuntimeException('Only the owned review fixture.');}$hash=fn($r)=>hash('sha256',json_encode($r->getAttributes(),JSON_THROW_ON_ERROR));$owner=\App\Models\User::where('phone','989121234560')->sole();$c=\App\Models\Course::sole();$r=\App\Models\CourseReview::first();if($r&&($r->user_id!==$owner->id||$r->course_id!==$c->id)){throw new RuntimeException('Unexpected source.');}$related=[];foreach(['payments','refunds','enrollments','lesson_progress','learning_reward_events','certificate_requests','course_certificates']as$t){$related[$t]=hash('sha256',json_encode(\Illuminate\Support\Facades\DB::table($t)->orderBy('id')->get()->all(),JSON_THROW_ON_ERROR));}$listing=app(\App\Services\CourseReviews::class)->publicListing($c);echo json_encode(['course_id'=>$c->id,'owner_id'=>$owner->id,'roles'=>$owner->roles()->orderBy('key')->pluck('key')->all(),'access_revision'=>$owner->access_revision,'review'=>$r?['id'=>$r->id,'revision'=>$r->revision,'state'=>$r->state,'public_enabled'=>$r->public_enabled,'version'=>$r->current_version,'draft'=>$r->draft,'hash'=>$hash($r)]:null,'publications'=>\App\Models\CourseReviewPublication::orderBy('id')->get()->map(fn($v)=>['number'=>$v->number,'hash'=>$hash($v),'definition'=>$v->definition])->all(),'submissions'=>\App\Models\CourseReviewSubmission::orderBy('id')->get()->map(fn($v)=>['status'=>$v->status,'hash'=>$hash($v)])->all(),'withdrawals'=>\App\Models\CourseReviewWithdrawal::orderBy('id')->get()->map($hash)->all(),'audit_hash'=>hash('sha256',json_encode(\App\Models\AuditEvent::where('subject_type','course_review')->orderBy('id')->get()->map($hash)->all(),JSON_THROW_ON_ERROR)),'non_CMS'=>$related,'public_count'=>$listing['review_count'],'public_mean'=>$listing['review_mean'],'public_items'=>$listing['reviews']->items()],JSON_THROW_ON_ERROR);`;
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
function own() {
    return "/course-reviews/" + state().course_id;
}
function admin() {
    return "/admin/course-reviews/" + state().review.id;
}
function complete(s) {
    return (
        s.review?.revision === 12 &&
        s.review.version === 2 &&
        !s.review.public_enabled &&
        s.public_count === 0 &&
        s.withdrawals.length === 2 &&
        s.roles.join() === "org_admin" &&
        s.access_revision === 2
    );
}
async function revision(expected) {
    await networkIdle();
    const s = state();
    assert.equal(
        s.review?.revision,
        expected,
        await evaluate("document.body.innerText"),
    );
    assert.deepEqual(s.non_CMS, initialNonCMS);
}
async function save(def, expected) {
    await goto(own());
    await fill("[name=review_display_name]", def.display_name);
    await fill("[name=review_rating]", String(def.rating));
    await fill("[name=review_body]", def.body);
    await submit("[data-course-review-draft]");
    await revision(expected);
}
async function consent(expected) {
    await goto(own());
    assert.equal(
        await evaluate(
            'document.querySelector("[name=review_public_consent]").checked',
        ),
        false,
    );
    await click("[name=review_public_consent]");
    await submit("[data-course-review-submit]");
    await revision(expected);
}
async function review(action, note, expected) {
    await goto(admin());
    await fill("[name=review_action]", action);
    await fill("[name=review_admin_note]", note);
    if (action === "publish") await click("[name=review_admin_reviewed]");
    await submit("[data-course-review-admin-review]");
    await revision(expected);
}
async function withdraw(reason, expected) {
    await goto(own());
    await fill("[name=review_withdraw_reason]", reason);
    await submit("[data-course-review-withdraw]");
    await revision(expected);
}
async function jsonPost(url, payload) {
    lease();
    return evaluate(
        `(async()=>{const r=await fetch(${JSON.stringify(url)},{method:'POST',headers:{Accept:'application/json','Content-Type':'application/json','X-CSRF-TOKEN':document.querySelector('meta[name=csrf-token]').content},body:JSON.stringify(${JSON.stringify(payload)})});await r.text();return r.status})()`,
    );
}
async function publicCheck(index) {
    await goto(publicPath);
    const s = state();
    assert.deepEqual(s.non_CMS, initialNonCMS);
    assert.equal(s.public_count, index === null ? 0 : 1);
    assert.equal(
        s.public_mean,
        index === null ? null : definitions[index].rating,
    );
    assert.equal(await evaluate("window.reviewXss||0"), 0);
    assert.equal(
        await evaluate(
            'document.querySelectorAll("[data-public-course-review] img").length',
        ),
        0,
    );
    const text = await evaluate(
        'document.querySelector("[data-public-course-reviews]").textContent',
    );
    for (const privateText of [
        "بررسی نظر صرفاً آزمایشی",
        "یادداشت خصوصی",
        "دلیل خصوصی",
        "نام خصوصی",
        "متن خصوصی",
    ])
        assert(!text.includes(privateText));
    if (index !== null) {
        assert(text.includes(definitions[index].display_name));
        assert(text.includes(definitions[index].body));
        assert.deepEqual(Object.keys(s.public_items[0]).sort(), [
            "body",
            "display_name",
            "published_at",
            "rating",
        ]);
    } else
        assert(
            await evaluate(
                '!!document.querySelector("[data-public-reviews-empty]")',
            ),
        );
    await responsive();
}
try {
    lease();
    let s = state();
    assert.deepEqual(s.non_CMS, initialNonCMS);
    const replay = complete(s);
    if (!replay) {
        assert(
            !s.review || s.review.revision <= 12,
            "Known resumable fixture only",
        );
        if (!s.review) {
            await login("student");
            await goto("/course-reviews");
            await goto(own());
            assert.equal(
                await evaluate(
                    'document.querySelector("[name=review_display_name]").value',
                ),
                "",
            );
            assert.equal(
                await evaluate(
                    'document.querySelector("[name=review_rating]").value',
                ),
                "",
            );
            await publicCheck(null);
            await save(definitions[0], 1);
        }
        if (state().review.revision === 1) {
            await login("student");
            await consent(2);
            await publicCheck(null);
        }
        if (state().review.revision === 2) {
            await login("admin");
            await review("publish", "یادداشت خصوصی انتشار۹۹", 3);
        }
        if (state().review.revision === 3) {
            await publicCheck(0);
            await screenshot(
                "/tmp/kardorost-phase99-public-review-mobile.png",
                true,
                "[data-public-course-reviews]",
            );
            await login("student");
            await save(definitions[1], 4);
        }
        if (state().review.revision === 4) {
            await publicCheck(0);
            await login("student");
            await consent(5);
        }
        if (state().review.revision === 5) {
            await login("admin");
            await review("reject", "دلیل خصوصی اصلاح۹۹", 6);
        }
        if (state().review.revision === 6) {
            await publicCheck(0);
            await login("student");
            await goto(own());
            assert(
                (await evaluate("document.body.innerText")).includes(
                    "دلیل خصوصی اصلاح۹۹",
                ),
            );
            await withdraw("انصراف آزمایشی۹۹", 7);
            await publicCheck(null);
        }
        if (state().review.revision === 7) {
            await login("student");
            await save(definitions[2], 8);
        }
        if (state().review.revision === 8) {
            await login("student");
            await consent(9);
        }
        if (state().review.revision === 9) {
            await login("admin");
            await review("publish", "یادداشت خصوصی انتشار دوباره۹۹", 10);
        }
        if (state().review.revision === 10) {
            await publicCheck(2);
            await login("student");
            await save(definitions[3], 11);
            await goto(own());
            await responsive();
            await screenshot(
                "/tmp/kardorost-phase99-private-review-mobile.png",
            );
        }
        if (state().review.revision === 11) {
            if (state().roles.includes("student")) {
                await publicCheck(2);
                await login("admin");
                await goto("/admin/users?user_id=" + state().owner_id);
                await click('[data-user-id="' + state().owner_id + '"] button');
                await until(
                    '!!document.querySelector("[data-testid=user-access]")',
                );
                assert(
                    await evaluate(
                        'document.querySelector("[name=access_student]").checked',
                    ),
                );
                await click("[name=access_student]");
                await click("[name=access_org_admin]");
                await submit("[data-testid=user-access]");
                await networkIdle();
                assert.deepEqual(state().roles, ["org_admin"]);
                assert.equal(state().access_revision, 2);
            }
            await publicCheck(null);
            await login("organization", process.env.BROWSER_STUDENT_PHONE);
            await goto(own());
            assert.equal(
                await evaluate(
                    '!!document.querySelector("[data-course-review-draft]")',
                ),
                false,
            );
            assert(
                await evaluate(
                    '!!document.querySelector("[data-course-review-withdraw]")',
                ),
            );
            await withdraw("انصراف پس از تغییر نقش۹۹", 12);
        }
    }
    s = state();
    assert(complete(s));
    assert.deepEqual(s.review.draft, definitions[3]);
    assert.deepEqual(
        s.submissions.map((x) => x.status),
        ["published", "rejected", "published"],
    );
    assert.deepEqual(
        s.publications.map((x) => x.number),
        [1, 2],
    );
    assert.deepEqual(
        s.publications.map((x) => ({
            display_name: x.definition.display_name,
            rating: x.definition.rating,
            body: x.definition.body,
        })),
        [definitions[0], definitions[2]],
    );
    const final = structuredClone(s);
    await publicCheck(null);
    await login("organization", process.env.BROWSER_STUDENT_PHONE);
    await goto(own());
    assert.equal(
        await evaluate(
            '!!document.querySelector("[data-course-review-draft]")',
        ),
        false,
    );
    assert(
        (await evaluate("document.body.innerText")).includes(
            definitions[3].body,
        ),
    );
    await evaluate(
        'document.querySelector("[data-course-review-history]").open=true',
    );
    await screenshot(
        "/tmp/kardorost-phase99-review-history-mobile.png",
        false,
        "[data-course-review-history]",
    );
    await login("student", process.env.BROWSER_PEER_PHONE);
    await goto(own());
    assert.equal(
        await evaluate(
            'document.querySelector("[name=review_display_name]").value',
        ),
        "",
    );
    assert(
        !(await evaluate("document.body.innerText")).includes(
            definitions[3].body,
        ),
    );
    for (const role of ["student", "coach", "organization"]) {
        await login(
            role,
            role === "student" ? process.env.BROWSER_PEER_PHONE : undefined,
        );
        await goto("/" + role);
        assert.equal(await status(admin()), 403);
        assert.equal(
            await jsonPost(admin() + "/review", {
                revision: 12,
                action: "publish",
                reviewed: true,
            }),
            403,
        );
    }
    await login("admin");
    await goto(admin());
    await responsive();
    await screenshot(
        "/tmp/kardorost-phase99-admin-review-mobile.png",
        true,
        "[data-course-review-admin-selected]",
    );
    assert.equal(
        await jsonPost(admin() + "/review", {
            revision: 9,
            action: "publish",
            reviewed: true,
        }),
        422,
    );
    await networkIdle();
    assert.deepEqual(
        state(),
        final,
        "Readonly replay, forbidden access and stale approval must preserve all review/history/audit/nonCMS data.",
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
            publications: 2,
            submissions: 3,
            withdrawals: 2,
            final_revision: 12,
            owner_role_loss_via_admin_UI: true,
            non_CMS_unchanged: true,
            viewports: [320, 390, 768, 1440],
            external_requests: externalRequests.length,
        }),
    );
} finally {
    socket.close();
    await fetch("http://127.0.0.1:9222/json/close/" + target.id);
}
