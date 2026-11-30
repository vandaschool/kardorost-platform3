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
    new URL(base).port === "8049" &&
        process.env.DB_DATABASE ===
            "/tmp/kardorost-survey-authorization-browser.sqlite" &&
        process.env.BROWSER_PHP_BINARY,
    "Owned five-user survey-authorization fixture only",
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
    focus = "[data-survey-response]",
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

const surveyTitle = "نظرسنجی مجوز صرفاً آزمایشی۱۰۰";
const answerText =
    "پاسخ خصوصی صرفاً آزمایشی۱۰۰ <img src=x onerror=window.surveyXss=1>";
const initialNonCMS = JSON.parse(
    readFileSync("/tmp/kardorost-phase100-browser-initial-nonCMS.json", "utf8"),
);
const code = String.raw`require 'vendor/autoload.php';$app=require 'bootstrap/app.php';$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();if(\App\Models\User::count()!==5||\App\Models\User::where('name','like','بررسی مجوز نظرسنجی صرفاً آزمایشی %')->count()!==5||\App\Models\Course::count()!==1||\App\Models\Course::sole()->slug!=='software-survey-auth100'||\App\Models\Cohort::count()!==1||\App\Models\CourseSurvey::count()>1||\App\Models\SurveyPublication::count()>1||\App\Models\SurveyResponse::count()>1){throw new RuntimeException('Only the owned survey fixture.');}$hash=fn($r)=>hash('sha256',json_encode($r->getAttributes(),JSON_THROW_ON_ERROR));$survey=\App\Models\CourseSurvey::first();$publication=\App\Models\SurveyPublication::first();$response=\App\Models\SurveyResponse::first();$coach=\App\Models\User::where('phone','989121234561')->sole();$related=[];foreach(['payments','refunds','enrollments','lesson_progress','learning_reward_events','certificate_requests','course_certificates']as$t){$related[$t]=hash('sha256',json_encode(\Illuminate\Support\Facades\DB::table($t)->orderBy('id')->get()->all(),JSON_THROW_ON_ERROR));}echo json_encode(['course_id'=>\App\Models\Course::sole()->id,'cohort_id'=>\App\Models\Cohort::sole()->id,'assigned_coach_id'=>\App\Models\Course::sole()->coach_id,'coach'=>['id'=>$coach->id,'roles'=>$coach->roleKeys(),'active'=>$coach->is_active,'revision'=>$coach->access_revision],'survey'=>$survey?['id'=>$survey->id,'revision'=>$survey->revision,'available'=>$survey->available,'draft'=>$survey->draft,'hash'=>$hash($survey)]:null,'publication'=>$publication?['id'=>$publication->id,'revision'=>$publication->revision,'accepting'=>$publication->accepting,'definition'=>$publication->definition,'content_hash'=>$publication->content_hash,'hash'=>$hash($publication)]:null,'response'=>$response?['id'=>$response->id,'revision'=>$response->revision,'status'=>$response->status,'answers'=>$response->answers,'hash'=>$hash($response)]:null,'audit_hash'=>hash('sha256',json_encode(\App\Models\AuditEvent::where('action','like','survey.%')->orWhere('action','user.access_updated')->orWhere('action','course.coach_assigned')->orderBy('id')->get()->map($hash)->all(),JSON_THROW_ON_ERROR)),'non_CMS'=>$related],JSON_THROW_ON_ERROR);`;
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
    return "/admin/surveys/" + state().survey.id;
}
function report() {
    return "/survey-publications/" + state().publication.id + "/report";
}
function responsePath() {
    return "/survey-responses/" + state().response.id;
}
function complete(s) {
    return (
        s.survey?.revision === 4 &&
        !s.survey.available &&
        s.publication?.revision === 3 &&
        s.publication.accepting &&
        s.response?.status === "submitted" &&
        s.response.revision === 3 &&
        s.coach.active &&
        s.coach.roles.join() === "coach" &&
        s.coach.revision === 3 &&
        s.assigned_coach_id === s.coach.id
    );
}
async function check() {
    await networkIdle();
    assert.deepEqual(state().non_CMS, initialNonCMS);
}
async function button(text) {
    lease();
    await evaluate(
        `(()=>{const b=[...document.querySelectorAll('button')].find(b=>b.textContent.trim()===${JSON.stringify(text)});if(!b)throw Error('Button missing');b.click()})()`,
    );
    await networkIdle();
}
async function statusPost(url, payload) {
    lease();
    return evaluate(
        `(async()=>{const r=await fetch(${JSON.stringify(url)},{method:'POST',headers:{Accept:'application/json','Content-Type':'application/json','X-CSRF-TOKEN':document.querySelector('meta[name=csrf-token]').content},body:JSON.stringify(${JSON.stringify(payload)})});await r.text();return r.status})()`,
    );
}
async function changeCoachRole(student) {
    await login("admin");
    await goto("/admin/users?user_id=" + state().coach.id);
    await click('[data-user-id="' + state().coach.id + '"] button');
    await until('!!document.querySelector("[data-testid=user-access]")');
    await click("[name=access_coach]");
    await click("[name=access_student]");
    await submit("[data-testid=user-access]");
    await check();
    assert.deepEqual(state().coach.roles, [student ? "student" : "coach"]);
}
try {
    lease();
    let s = state();
    assert.deepEqual(s.non_CMS, initialNonCMS);
    const replay = complete(s);
    if (!replay) {
        if (!s.survey) {
            await login("admin");
            await goto("/admin/surveys");
            await evaluate(
                'document.querySelector("[data-survey-create]").closest("details").open=true',
            );
            await fill("[name=survey_cohort]", String(s.cohort_id));
            await fill("[name=survey_title]", surveyTitle);
            await submit("[data-survey-create]");
            await check();
            assert.equal(state().survey.revision, 1);
        }
        if (state().survey.revision === 1) {
            await login("admin");
            await goto(edit());
            await fill(
                "[name=survey_description]",
                "بررسی نرم‌افزار؛ این پرسش‌ها ابزار خودشناسی یا ارزیابی رسمی نیستند.",
            );
            await fill("[name=survey_mode]", "identified");
            await click("[data-add-survey-question]");
            await fill(
                '[data-survey-question="0"] input:not([type=checkbox])',
                "امتیاز تجربه آزمایشی",
            );
            await click("[data-add-survey-question]");
            await fill(
                '[data-survey-question="1"] input:not([type=checkbox])',
                "توضیح صرفاً آزمایشی",
            );
            await fill('[data-survey-question="1"] select', "text");
            await submit("[data-survey-draft]");
            await check();
            assert.equal(state().survey.revision, 2);
        }
        if (state().survey.revision === 2) {
            await login("admin");
            await goto(edit());
            await click("[data-survey-publish] [type=checkbox]");
            await submit("[data-survey-publish]");
            await check();
            assert.equal(state().survey.revision, 3);
        }
        if (!state().response) {
            await login("student");
            await goto("/surveys");
            await click("[data-survey-offer] button");
            await check();
            assert.equal(state().response.revision, 1);
        }
        if (state().response.revision === 1) {
            await login("student");
            await goto(responsePath());
            await fill("[data-survey-response] select", "4");
            await button("ذخیره و ادامه بعداً");
            await check();
            assert.equal(state().response.revision, 2);
        }
        if (state().publication.revision === 1) {
            await login("admin");
            await goto(edit());
            await button("بستن دریافت این نسخه");
            await check();
            assert.equal(state().publication.revision, 2);
        }
        if (state().publication.revision === 2) {
            await login("student");
            await goto(responsePath());
            assert(
                await evaluate(
                    'document.querySelector("[data-survey-response] select").disabled',
                ),
            );
            assert.equal(
                await statusPost(responsePath() + "/submit", {
                    revision: 2,
                    answers: {},
                }),
                422,
            );
            await login("admin");
            await goto(edit());
            await button("بازکردن دریافت این نسخه");
            await check();
            assert.equal(state().publication.revision, 3);
        }
        if (state().response.status === "in_progress") {
            await login("student");
            await goto(responsePath());
            await fill("[data-survey-response] textarea", answerText);
            await submit("[data-survey-response]");
            await check();
            assert.equal(state().response.status, "submitted");
            await responsive();
            await screenshot(
                "/tmp/kardorost-phase100-survey-response-mobile.png",
            );
        }
        const frozen = {
            publication: state().publication,
            response: state().response,
        };
        await login("coach");
        await goto(report());
        assert(
            (await evaluate("document.body.innerText")).includes(answerText),
        );
        assert.equal(await evaluate("window.surveyXss||0"), 0);
        await responsive();
        await screenshot(
            "/tmp/kardorost-phase100-survey-report-mobile.png",
            true,
            "[data-survey-stat]",
        );
        lease();
        const csv = await evaluate(
            `(async()=>{const r=await fetch('/survey-publications/${state().publication.id}/export?dataset=responses');return {status:r.status,cache:r.headers.get('Cache-Control'),body:await r.text()}})()`,
        );
        assert.equal(csv.status, 200);
        assert(csv.cache.includes("no-store"));
        assert(csv.body.includes(answerText));
        assert(!csv.body.includes("989121234560"));
        await login("admin");
        await goto("/admin/courses");
        lease();
        await fill('select[aria-label="مربی دوره"]', "");
        await check();
        assert.equal(state().assigned_coach_id, null);
        await login("coach");
        await goto("/coach");
        assert.equal(await status(report()), 403);
        assert.equal(
            await status(
                "/survey-publications/" +
                    state().publication.id +
                    "/export?dataset=responses",
            ),
            403,
        );
        await login("admin");
        await goto("/admin/courses");
        lease();
        await fill('select[aria-label="مربی دوره"]', String(state().coach.id));
        await check();
        assert.equal(state().assigned_coach_id, state().coach.id);
        if (state().coach.revision === 1) await changeCoachRole(true);
        if (state().coach.roles.includes("student")) {
            await login("student", process.env.BROWSER_COACH_PHONE);
            await goto("/student");
            assert.equal(await status(report()), 403);
            assert.equal(
                await status(
                    "/survey-publications/" +
                        state().publication.id +
                        "/export?dataset=responses",
                ),
                403,
            );
            await changeCoachRole(false);
        }
        assert.deepEqual(state().publication, frozen.publication);
        assert.deepEqual(state().response, frozen.response);
        await login("admin");
        await goto(edit());
        await button("توقف شروع پاسخ تازه");
        await check();
        assert.equal(state().survey.revision, 4);
    }
    assert(complete(state()));
    const final = state();
    await login("coach");
    await goto(report());
    assert((await evaluate("document.body.innerText")).includes(answerText));
    assert.equal(
        await evaluate('document.querySelectorAll("main img").length'),
        0,
    );
    await responsive();
    await login("student");
    await goto(responsePath());
    assert(
        await evaluate(
            'document.querySelector("[data-survey-response] select").disabled',
        ),
    );
    assert.equal(await status(report()), 403);
    assert.equal(
        await status(
            "/survey-publications/" +
                state().publication.id +
                "/export?dataset=responses",
        ),
        403,
    );
    await login("organization");
    await goto("/organization");
    assert.equal(await status(report()), 403);
    assert.equal(
        await status(
            "/survey-publications/" +
                state().publication.id +
                "/export?dataset=responses",
        ),
        403,
    );
    await login("admin");
    await goto(edit());
    assert.equal(
        await statusPost(
            "/admin/survey-publications/" +
                state().publication.id +
                "/receiving",
            { revision: 1, accepting: false },
        ),
        422,
    );
    await check();
    assert.deepEqual(
        state(),
        final,
        "Readonly replay must preserve survey, frozen response, permissions, financial/learning data and audits",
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
            real_admin_create_draft_publish_receiving_and_availability: true,
            publication: 1,
            submitted_response: 1,
            coach_assignment_and_role_loss_denied: true,
            private_csv_checked_without_identifiers: true,
            non_CMS_unchanged: true,
            viewports: [320, 390, 768, 1440],
            external_requests: 0,
        }),
    );
} finally {
    socket.close();
    await fetch("http://127.0.0.1:9222/json/close/" + target.id);
}
