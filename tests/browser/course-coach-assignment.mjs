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
    new URL(base).port === "8060" &&
        process.env.DB_DATABASE ===
            "/tmp/kardorost-phase111-course-coach-browser.sqlite" &&
        process.env.BROWSER_PHP_BINARY,
    "Owned seven-user phase111 course coach fixture only",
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
async function screenshot(
    path,
    reload = true,
    focus = "[data-course-coach-editor]",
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
        readFileSync("/tmp/kardorost-phase111-browser-config.json", "utf8"),
    );
    const code = String.raw`require 'vendor/autoload.php';$app=require 'bootstrap/app.php';$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();if(config('database.default')!=='sqlite'||config('database.connections.sqlite.database')!=='/tmp/kardorost-phase111-course-coach-browser.sqlite'||\App\Models\User::count()!==7||\App\Models\Course::count()!==2||\App\Models\Course::orderBy('id')->first()->slug!=='software-course-coach111-1')throw new RuntimeException('Owned phase111 fixture only');$config=json_decode(file_get_contents('/tmp/kardorost-phase111-browser-config.json'),true);$courses=\App\Models\Course::orderBy('id')->get();$ind=[];foreach(array_filter(array_keys($config['independent']),fn($t)=>$t!=='course_catalogue')as$t)$ind[$t]=hash('sha256',json_encode(\Illuminate\Support\Facades\DB::table($t)->orderBy('id')->get()->all(),JSON_THROW_ON_ERROR));$ind['course_catalogue']=hash('sha256',json_encode($courses->map(fn($c)=>$c->only('id','title','slug','description','price','stage','is_published'))->all(),JSON_THROW_ON_ERROR));$hash=fn($r)=>hash('sha256',json_encode($r->getAttributes(),JSON_THROW_ON_ERROR));$service=app(\App\Services\CourseCoachAssignments::class);echo json_encode(['courses'=>$courses->map(fn($c)=>['id'=>$c->id,'coach_id'=>$c->coach_id===null?null:(int)$c->coach_id,'hash'=>$hash($c),'editor'=>$service->editor($c)])->all(),'states'=>\App\Models\CourseCoachState::orderBy('course_id')->get()->map(fn($s)=>['course_id'=>$s->course_id,'revision'=>$s->revision,'hash'=>$hash($s)])->all(),'audits'=>\App\Models\AuditEvent::where('action','course.coach_assigned')->orderBy('id')->get()->map(fn($a)=>['actor_id'=>$a->actor_id,'subject_id'=>$a->subject_id,'metadata'=>$a->metadata,'hash'=>$hash($a)])->all(),'users'=>\App\Models\User::orderBy('id')->get()->map(fn($u)=>['id'=>$u->id,'roles'=>$u->roles()->orderBy('key')->pluck('key')->all(),'active'=>$u->is_active,'revision'=>$u->access_revision])->all(),'independent'=>$ind],JSON_THROW_ON_ERROR);`;
    function state() {
        const result = JSON.parse(
            execFileSync(process.env.BROWSER_PHP_BINARY, ["-r", code], {
                encoding: "utf8",
                env: {
                    ...process.env,
                    DB_CONNECTION: "sqlite",
                    SMS_DRIVER: "disabled",
                },
            }),
        );
        assert(
            JSON.stringify(result.independent) ===
                JSON.stringify(config.independent),
            "Sixteen frozen course, learning, enrollment and finance projections stay unchanged",
        );
        return result;
    }
    const id = config.courses[0],
        otherId = config.courses[1],
        first = config.users[1],
        second = config.users[4],
        third = config.users[5];
    const rootSelector = '[data-course-coach-editor="' + id + '"]';
    const formSelector = '[data-coach-assignment="' + id + '"]';
    const progressPath = "/tmp/kardorost-phase111-browser-progress.json";
    const completedPath = "/tmp/kardorost-phase111-browser-completed.json";
    let progress;
    try {
        progress = JSON.parse(readFileSync(progressPath, "utf8"));
    } catch (error) {
        if (error.code !== "ENOENT") throw error;
        progress = {};
    }
    function payload(current, target) {
        return {
            coach_id: target,
            revision: current.courses[0].editor.revision,
            fingerprint: current.courses[0].editor.fingerprint,
            reviewed: true,
        };
    }
    async function saveProgress() {
        lease();
        await writeFile(progressPath, JSON.stringify(progress), {
            mode: 0o600,
        });
    }
    async function mutation(data) {
        lease();
        const cookies = (await send("Network.getCookies", { urls: [base] }))
            .cookies;
        const cookie = cookies
            .map((item) => item.name + "=" + item.value)
            .join("; ");
        const xsrf = cookies.find((item) => item.name === "XSRF-TOKEN");
        assert(
            xsrf,
            "The owned fixture session must include its current CSRF cookie",
        );
        const agent = await evaluate("navigator.userAgent");
        const referer = await evaluate("location.href");
        assert(
            new URL(referer).origin === new URL(base).origin,
            "The HTTP helper stays in the owned browser origin",
        );
        const response = await fetch(base + "/admin/courses/" + id + "/coach", {
            method: "PATCH",
            redirect: "manual",
            headers: {
                Cookie: cookie,
                Accept: "application/json",
                "Content-Type": "application/json",
                "X-XSRF-TOKEN": decodeURIComponent(xsrf.value),
                "User-Agent": agent,
                Referer: referer,
                Origin: new URL(base).origin,
            },
            body: JSON.stringify(data),
        });
        await response.text();
        if (![302, 303].includes(response.status)) return response.status;
        const destination = new URL(response.headers.get("Location"), base);
        assert(
            destination.origin === new URL(base).origin &&
                ["/admin", "/admin/courses", "/admin/users"].includes(
                    destination.pathname,
                ),
            "Only the owned fixture admin redirect is allowed",
        );
        const redirected = await fetch(destination.href, {
            method: "GET",
            redirect: "manual",
            headers: { Cookie: cookie, "User-Agent": agent },
        });
        await redirected.text();
        return redirected.status;
    }
    async function openEditor() {
        if (await evaluate("location.pathname!=='/admin/courses'"))
            await goto("/admin/courses");
        await evaluate(
            `document.querySelector(${JSON.stringify(rootSelector)}).open=true`,
        );
        await until(
            `!!document.querySelector(${JSON.stringify(formSelector)})`,
        );
    }
    async function choose(target) {
        await openEditor();
        await fill(
            formSelector + " [name=course_coach_id]",
            target === null ? "" : String(target),
        );
        await until(
            `!document.querySelector('${formSelector} [name=course_coach_reviewed]').checked`,
        );
        await click(formSelector + " [name=course_coach_reviewed]");
        await submit(formSelector);
        await networkIdle();
        await until(
            `!document.querySelector('${formSelector} [name=course_coach_reviewed]').checked`,
        );
        assert.equal(state().courses[0].coach_id, target);
    }
    async function changeSecondRole(role) {
        if (state().users[4].roles.join() === role) return;
        await login("admin", "989121234566");
        await goto("/admin/users?user_id=" + second);
        await click('[data-user-id="' + second + '"] button');
        await until("!!document.querySelector('[data-testid=user-access]')");
        for (const key of ["student", "coach", "org_admin", "admin"]) {
            const selector = "[name=access_" + key + "]";
            if (
                (await evaluate(
                    `document.querySelector(${JSON.stringify(selector)}).checked`,
                )) !==
                (key === role)
            )
                await click(selector);
        }
        await submit("[data-testid=user-access]");
        await until("!document.querySelector('[data-testid=user-access]')");
        assert.equal(state().users[4].roles.join(), role);
    }
    let current = state();
    const initial = current;
    let completedRecord;
    try {
        completedRecord = JSON.parse(readFileSync(completedPath, "utf8"));
    } catch (error) {
        if (error.code !== "ENOENT") throw error;
    }
    const readonly =
        !!completedRecord &&
        current.courses[0].coach_id === null &&
        current.states.length === 1 &&
        current.states[0].revision >= 3;
    if (readonly)
        assert(
            JSON.stringify(current) === JSON.stringify(completedRecord),
            "Completed assignment source/history/roles and all independent facts must stay unchanged",
        );
    if (!readonly) {
        if (!progress.original) {
            assert.equal(current.states.length, 0);
            progress.original = payload(current, second);
            await saveProgress();
        }
        if (current.states.length === 0) {
            await login("coach", "989121234561");
            assert.equal(await status("/teaching/" + id), 200);
            await login("coach", "989121234564");
            assert.equal(await status("/teaching/" + id), 403);
            await login("admin");
            await openEditor();
            const before = state();
            await fill(
                formSelector + " [name=course_coach_id]",
                String(second),
            );
            assert(
                JSON.stringify(state()) === JSON.stringify(before),
                "Changing select must not auto-save",
            );
            assert(
                await evaluate(
                    `document.querySelector('${formSelector} button.btn.secondary').disabled`,
                ),
            );
            await click(formSelector + " [name=course_coach_reviewed]");
            await fill(formSelector + " [name=course_coach_id]", String(third));
            await until(
                `!document.querySelector('${formSelector} [name=course_coach_reviewed]').checked`,
            );
            await fill(
                formSelector + " [name=course_coach_id]",
                String(second),
            );
            await click(formSelector + " [name=course_coach_reviewed]");
            await responsive();
            await screenshot(
                "/tmp/kardorost-phase111-coach-review-mobile.png",
                false,
                formSelector,
            );
            await submit(formSelector);
            await networkIdle();
            await until(
                `!document.querySelector('${formSelector} [name=course_coach_reviewed]').checked`,
            );
            current = state();
            assert.equal(current.courses[0].coach_id, second);
            assert.equal(current.states[0].revision, 1);
            assert.equal(current.audits.length, 1);
        }
        current = state();
        if (current.states[0].revision === 1) {
            assert.equal(current.courses[0].coach_id, second);
            await login("admin");
            const before = state();
            assert.equal(await mutation(progress.original), 200);
            assert(
                JSON.stringify(state()) === JSON.stringify(before),
                "Exact retry adds no audit, revision, course touch or role grant",
            );
            for (const bad of [
                { ...progress.original, coach_id: third },
                { ...progress.original, reviewed: false },
            ])
                assert.equal(await mutation(bad), 422);
            assert(JSON.stringify(state()) === JSON.stringify(before));
            if (!progress.role_loss_verified) {
                if (state().users[4].roles.join() === "coach") {
                    await login("coach", "989121234561");
                    assert.equal(await status("/teaching/" + id), 403);
                    await login("coach", "989121234564");
                    assert.equal(await status("/teaching/" + id), 200);
                }
                await changeSecondRole("student");
                await login("admin", "989121234566");
                const peerBefore = state();
                assert.equal(
                    await mutation(progress.original),
                    422,
                    "Another admin cannot reuse the historical request identity",
                );
                assert.equal(
                    await mutation(payload(peerBefore, second)),
                    200,
                    "A fresh unchanged choice does not grant a role",
                );
                assert(JSON.stringify(state()) === JSON.stringify(peerBefore));
                await login("admin");
                const roleBefore = state();
                assert.equal(await mutation(progress.original), 200);
                assert(
                    JSON.stringify(state()) === JSON.stringify(roleBefore),
                    "Historical retry after role loss never regrants Coach",
                );
                assert.equal(state().users[4].roles.join(), "student");
                progress.role_loss_verified = true;
                await saveProgress();
            }
            await changeSecondRole("coach");
            progress.role_restored = true;
            await saveProgress();
        }
        current = state();
        if (!progress.stale_form_verified) {
            await login("admin");
            if (current.courses[0].coach_id === first) {
                await choose(second);
                current = state();
            }
            assert.equal(current.courses[0].coach_id, second);
            await openEditor();
            await fill(formSelector + " [name=course_coach_id]", String(third));
            await click(formSelector + " [name=course_coach_reviewed]");
            const competing = payload(current, first);
            assert.equal(await mutation(competing), 200);
            const afterCompeting = state();
            assert.equal(afterCompeting.courses[0].coach_id, first);
            await submit(formSelector);
            await networkIdle();
            await openEditor();
            await until(
                `!!document.querySelector('${formSelector} [role=alert]')`,
            );
            assert(
                JSON.stringify(state()) === JSON.stringify(afterCompeting),
                "Stale actual UI submission cannot overwrite the competing assignment",
            );
            await until(
                `document.querySelector('${formSelector} [name=course_coach_id]').value===${JSON.stringify(String(first))}&&!document.querySelector('${formSelector} [name=course_coach_reviewed]').checked`,
            );
            await responsive();
            await screenshot(
                "/tmp/kardorost-phase111-coach-stale-mobile.png",
                false,
                formSelector,
            );
            progress.stale_form_verified = true;
            await saveProgress();
        }
        current = state();
        if (current.courses[0].coach_id !== null) {
            assert.equal(current.courses[0].coach_id, first);
            await login("admin");
            const before = state();
            assert.equal(await mutation(progress.original), 422);
            assert.equal(
                await mutation({ ...progress.original, coach_id: third }),
                422,
                "Away-and-back source needs its newer revision",
            );
            assert(JSON.stringify(state()) === JSON.stringify(before));
            await openEditor();
            await choose(null);
            current = state();
            assert(current.states[0].revision >= 3);
            assert.equal(current.audits.length, current.states[0].revision);
        }
    }
    current = state();
    assert.equal(current.states.length, 1);
    assert.equal(current.states[0].course_id, id);
    assert(current.states[0].revision >= 3);
    assert.equal(current.audits.length, current.states[0].revision);
    assert.equal(current.courses[0].coach_id, null);
    assert.equal(current.courses[1].coach_id, first);
    assert.equal(current.courses[1].editor.revision, 0);
    assert.equal(current.users[4].roles.join(), "coach");
    const completed = current;
    await login("admin");
    await openEditor();
    const beforeNoop = state();
    await choose(null);
    assert(
        JSON.stringify(state()) === JSON.stringify(beforeNoop),
        "Fresh explicit unchanged removal is a no-op",
    );
    assert.equal(await mutation(progress.original), 422);
    await responsive();
    await screenshot(
        "/tmp/kardorost-phase111-coach-final-mobile.png",
        false,
        rootSelector,
    );
    assert.equal(await status("/teaching/" + id), 200);
    for (const [role, phone] of [
        ["coach", "989121234561"],
        ["coach", "989121234564"],
    ]) {
        await login(role, phone);
        assert.equal(await status("/teaching/" + id), 403);
    }
    await login("student");
    await goto("/learning/" + config.enrollment_id);
    await responsive();
    assert.equal(await status("/learning/" + config.enrollment_id), 200);
    for (const [role, phone] of [
        ["student", "989121234560"],
        ["coach", "989121234561"],
        ["organization", "989121234563"],
    ]) {
        await login(role, phone);
        assert.equal(await status("/admin/courses"), 403);
        assert.equal(await mutation(payload(completed, second)), 403);
    }
    assert(
        JSON.stringify(state()) === JSON.stringify(completed),
        "Only-read and refused operations keep source, assignment hashes, all history and role/access revisions unchanged",
    );
    assert.deepEqual(externalRequests, []);
    assert.deepEqual(exceptions, []);
    if (!readonly) {
        lease();
        await writeFile(completedPath, JSON.stringify(state()), {
            mode: 0o600,
        });
    } else assert(JSON.stringify(initial) === JSON.stringify(state()));
    console.log(
        JSON.stringify({
            result: "passed",
            mode: readonly
                ? "completed_read_only"
                : "positive_and_completed_read_only",
            synthetic_users: 7,
            courses: 2,
            free_active_enrollment: 1,
            assignment_states: 1,
            assignment_revision: current.states[0].revision,
            assignment_audits: current.audits.length,
            final_coach: null,
            second_course_unchanged: true,
            selection_requires_review_and_does_not_auto_save: true,
            changing_choice_clears_review: true,
            exact_actor_bound_retry_no_duplicate_audit_or_role_regrant: true,
            stale_actual_UI_form_and_away_and_back_revision_refused: true,
            old_retry_does_not_restore_later_choice: true,
            current_teaching_access_tracks_assignment: true,
            frozen_finance_and_learning_hashes: 16,
            source_history_and_roles_unchanged: true,
            other_roles_GET_PATCH_403: 3,
            external_requests: 0,
            viewports: [320, 390, 768, 1440],
            actual_funds_or_official_credentials: false,
        }),
    );
} finally {
    await send("Page.close");
    socket.close();
}
