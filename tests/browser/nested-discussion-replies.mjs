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
    new URL(base).port === "8047" &&
        process.env.DB_DATABASE ===
            "/tmp/kardorost-nested-discussion-browser.sqlite" &&
        process.env.BROWSER_PHP_BINARY,
    "Owned five-user nested-reply fixture only",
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
async function screenshot(path, reload = true) {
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
        "(()=>{const editor=document.querySelector('[data-reply-target]');if(editor)editor.scrollIntoView({block:'center'});else window.scrollTo(0,0)})()",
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

const title = "پرسش پاسخ صرفاً آزمایشی۹۸",
    rootBody = "متن مرجع آزمایشی۹۸ <img src=x onerror=window.nestedXss=1>",
    childBody = "پاسخ مدرس به پیام اول۹۸",
    editedBody = "متن ویرایش‌شده مدرس۹۸",
    grandBody = "پاسخ دانشجو به پاسخ مدرس۹۸",
    flatBody = "پاسخ مستقل دانشجو۹۸";
const initialNonCMS = JSON.parse(
    readFileSync("/tmp/kardorost-phase98-browser-initial-nonCMS.json", "utf8"),
);
const code = String.raw`require 'vendor/autoload.php';$app=require 'bootstrap/app.php';$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();if(\App\Models\User::count()!==5||\App\Models\User::where('name','like','بررسی پاسخ صرفاً آزمایشی %')->count()!==5||\App\Models\Course::count()!==1||\App\Models\Cohort::count()!==1||\App\Models\CourseDiscussion::count()>1||\App\Models\DiscussionPost::count()>4){throw new RuntimeException('Only the owned nested-reply fixture.');}$hash=fn($r)=>hash('sha256',json_encode($r->getAttributes(),JSON_THROW_ON_ERROR));$d=\App\Models\CourseDiscussion::first();$posts=$d?$d->posts()->orderBy('id')->get()->map(fn($p)=>['id'=>$p->id,'parent'=>$p->parent_post_id,'body'=>$p->body,'hidden'=>$p->hidden,'revision'=>$p->revision,'hash'=>$hash($p),'revisions'=>$p->revisions()->orderBy('revision')->get()->map(fn($v)=>['parent'=>$v->parent_post_id,'revision'=>$v->revision,'hidden'=>$v->hidden,'body'=>$v->body,'hash'=>$hash($v)])->all()])->all():[];$related=[];foreach(['payments','refunds','enrollments','lesson_progress','learning_reward_events','certificate_requests','course_certificates']as$t){$related[$t]=hash('sha256',json_encode(\Illuminate\Support\Facades\DB::table($t)->orderBy('id')->get()->all(),JSON_THROW_ON_ERROR));}echo json_encode(['cohort_id'=>\App\Models\Cohort::sole()->id,'discussion'=>$d?['id'=>$d->id,'hash'=>$hash($d),'hidden'=>$d->hidden,'locked'=>$d->locked]:null,'posts'=>$posts,'non_CMS'=>$related,'audit_hash'=>hash('sha256',json_encode(\App\Models\AuditEvent::where('subject_type','course_discussion')->orderBy('id')->get()->map($hash)->all(),JSON_THROW_ON_ERROR))],JSON_THROW_ON_ERROR);`;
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
function complete(s) {
    const p = s.posts;
    return (
        p.length === 4 &&
        p[0].body === rootBody &&
        p[0].revision === 1 &&
        p[1].body === editedBody &&
        p[1].revision === 4 &&
        !p[1].hidden &&
        p[1].parent === p[0].id &&
        p[2].body === grandBody &&
        p[2].parent === p[1].id &&
        p[3].body === flatBody &&
        p[3].parent === null &&
        !s.discussion.hidden &&
        !s.discussion.locked
    );
}
function path() {
    return "/discussions/" + state().discussion.id;
}
async function detail() {
    await goto(path());
}
async function select(id) {
    await click('[data-parent-reply-select="' + id + '"]');
    await until("!!document.querySelector('[data-reply-target]')");
}
async function reply(body) {
    await fill("[name=reply_body]", body);
    await submit("[data-discussion-reply]");
    await networkIdle();
    await detail();
}
async function moderate(id, reason) {
    await detail();
    await evaluate(
        `document.querySelector('[data-post-moderate="${id}"]').closest('details').open=true`,
    );
    await fill('[data-post-moderate="' + id + '"] textarea', reason);
    await submit('[data-post-moderate="' + id + '"]');
    await networkIdle();
    await detail();
}
async function jsonPost(url, payload) {
    lease();
    return evaluate(
        `(async()=>{const r=await fetch(${JSON.stringify(url)},{method:'POST',headers:{Accept:'application/json','Content-Type':'application/json','X-CSRF-TOKEN':document.querySelector('meta[name=csrf-token]').content},body:JSON.stringify(${JSON.stringify(payload)})});const status=r.status;await r.text();return status})()`,
    );
}
async function safePublicText() {
    assert.equal(await evaluate("window.nestedXss||0"), 0);
    assert.equal(
        await evaluate(
            "document.querySelectorAll('[data-discussion-post] img').length",
        ),
        0,
    );
}
try {
    lease();
    const initial = state(),
        replay = complete(initial);
    assert.deepEqual(initial.non_CMS, initialNonCMS);
    if (!replay) {
        if (!state().discussion) {
            await login("student");
            await goto("/cohorts/" + state().cohort_id + "/discussions");
            await evaluate(
                "document.querySelector('[data-discussion-create]').closest('details').open=true",
            );
            await fill("[name=discussion_title]", title);
            await fill("[name=discussion_body]", rootBody);
            await submit("[data-discussion-create]");
            await networkIdle();
            assert.equal(state().posts.length, 1);
        }
        if (state().posts.length === 1) {
            await login("coach");
            await detail();
            const before = state();
            await select(before.posts[0].id);
            assert.deepEqual(state(), before);
            await reply(childBody);
            assert.equal(state().posts[1].parent, state().posts[0].id);
        }
        if (state().posts.length === 2) {
            await login("student");
            await detail();
            await select(state().posts[1].id);
            await reply(grandBody);
            assert.equal(state().posts[2].parent, state().posts[1].id);
        }
        if (state().posts.length === 3) {
            await login("student");
            await detail();
            await fill("[name=reply_body]", flatBody);
            await select(state().posts[0].id);
            const before = state();
            await click("[data-reply-target-cancel]");
            assert.equal(
                await evaluate(
                    "document.querySelector('[name=reply_body]').value",
                ),
                flatBody,
            );
            assert.deepEqual(state(), before);
            await reply(flatBody);
            assert.equal(state().posts[3].parent, null);
        }
        const child = state().posts[1],
            grand = state().posts[2];
        if (child.revision === 1) {
            await login("coach");
            await detail();
            await evaluate(
                `Array.from(document.querySelectorAll('[data-discussion-post="${child.id}"] button')).find(e=>e.textContent.trim()==='ویرایش پیام من').click()`,
            );
            await fill(
                '[data-post-edit="' + child.id + '"] textarea',
                editedBody,
            );
            await submit('[data-post-edit="' + child.id + '"]');
            await networkIdle();
            await detail();
            assert.equal(state().posts[1].revision, 2);
            assert.equal(state().posts[2].hash, grand.hash);
        }
        if (state().posts[1].revision === 2) {
            await login("admin");
            await moderate(child.id, "دلیل خصوصی پنهان‌سازی آزمایشی۹۸");
            assert(state().posts[1].hidden);
        }
        if (state().posts[1].hidden) {
            await login("student");
            await detail();
            const selector =
                '[data-discussion-post="' + grand.id + '"] [data-parent-reply]';
            assert.equal(
                await evaluate(
                    `document.querySelector(${JSON.stringify(selector)}).querySelector('a')===null`,
                ),
                true,
            );
            assert.equal(
                await evaluate(
                    `document.querySelector(${JSON.stringify(selector)}).innerText.includes(${JSON.stringify(editedBody)})`,
                ),
                false,
            );
            assert.equal(
                await evaluate(
                    `!!document.querySelector('[data-parent-reply-select="${child.id}"]')`,
                ),
                false,
            );
            assert.equal(
                await evaluate(
                    "document.body.innerText.includes('دلیل خصوصی پنهان‌سازی آزمایشی۹۸')",
                ),
                false,
            );
            const before = state();
            assert.equal(
                await jsonPost(path() + "/posts", {
                    body: "ارسال غیرمجاز آزمایشی",
                    request_key: crypto.randomUUID(),
                    parent_post_id: child.id,
                }),
                422,
            );
            assert.deepEqual(state(), before);
            await login("admin");
            await moderate(child.id, "بازگرداندن نمایش آزمایشی۹۸");
            assert.equal(state().posts[1].revision, 4);
            assert(!state().posts[1].hidden);
            assert.equal(state().posts[2].hash, grand.hash);
        }
    }
    const frozen = state();
    assert(complete(frozen));
    assert.deepEqual(frozen.non_CMS, initialNonCMS);
    assert.equal(
        frozen.posts.reduce((n, p) => n + p.revisions.length, 0),
        7,
    );
    assert(
        frozen.posts[1].revisions.every((v) => v.parent === frozen.posts[0].id),
    );
    await login("student");
    await detail();
    await safePublicText();
    assert.equal(
        await evaluate(
            `document.querySelector('[data-discussion-post="${frozen.posts[2].id}"] [data-parent-reply]').innerText.includes(${JSON.stringify(editedBody)})`,
        ),
        true,
    );
    const link = await evaluate(
        `document.querySelector('[data-discussion-post="${frozen.posts[2].id}"] [data-parent-reply-link]').getAttribute('href')`,
    );
    assert.equal(link, path() + "/posts/" + frozen.posts[1].id + "/locate");
    await click(
        '[data-discussion-post="' +
            frozen.posts[2].id +
            '"] [data-parent-reply-link]',
    );
    await until(`location.hash==='#post-${frozen.posts[1].id}'`);
    await responsive();
    await screenshot("/tmp/kardorost-nested98-detail-mobile.png");
    await select(frozen.posts[2].id);
    assert.deepEqual(state(), frozen);
    await screenshot("/tmp/kardorost-nested98-target-mobile.png", false);
    await click("[data-reply-target-cancel]");
    assert.equal(
        await status(path() + "/posts/" + frozen.posts[1].id + "/history"),
        403,
    );
    await login("student", process.env.BROWSER_PEER_PHONE);
    await detail();
    await safePublicText();
    await responsive();
    await login("coach");
    await goto(path() + "/posts/" + frozen.posts[1].id + "/history");
    assert(
        await evaluate(
            "document.body.innerText.includes('متن پیام مرجع در این سابقه کپی نشده است.')",
        ),
    );
    await responsive();
    await screenshot("/tmp/kardorost-nested98-history-mobile.png");
    await login("organization");
    assert.equal(await status(path()), 403);
    assert.equal(
        await jsonPost(path() + "/posts", {
            body: "غیرمجاز",
            request_key: crypto.randomUUID(),
            parent_post_id: frozen.posts[0].id,
        }),
        403,
    );
    assert.deepEqual(state(), frozen);
    assert.deepEqual(exceptions, []);
    assert.deepEqual(externalRequests, []);
    console.log(
        JSON.stringify({
            result: "passed",
            completed_readonly_replay: replay,
            positive_nested_edit_hide_restore_flow: !replay,
            posts: 4,
            revisions: 7,
            two_reference_levels_and_independent_reply: true,
            unchanged_learning_financial_reward_certificate_rows: true,
            private_reason_and_hidden_parent_context_protected: true,
            history_student403: true,
            organization_GET_POST403: true,
            widths: [320, 390, 768, 1440],
            external_requests: 0,
        }),
    );
} finally {
    socket.close();
    await fetch("http://127.0.0.1:9222/json/close/" + target.id);
}
