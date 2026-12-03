import { execFileSync } from "node:child_process";
import { readFileSync } from "node:fs";
import assert from "node:assert/strict";
import { writeFile } from "node:fs/promises";
const base = process.env.BROWSER_BASE_URL;
const password = process.env.BROWSER_PASSWORD;
const fixturePort = "8091";
const fixtureDatabase =
    "/tmp/kardorost-phase136final-coach-review-browser.sqlite";
const fixtureConfig = "/tmp/kardorost-phase136final-browser-config.json";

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
    new URL(base).port === fixturePort &&
        process.env.DB_DATABASE === fixtureDatabase &&
        process.env.BROWSER_PHP_BINARY,
    "Owned phase136final submission review fixture only",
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
    if (await evaluate(`location.href===${JSON.stringify(base + path)}`)) {
        await send("Page.reload", { ignoreCache: true });
    } else {
        await send("Page.navigate", { url: base + path });
    }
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
            if (
                await evaluate(
                    `location.pathname==='/${role === "org_admin" ? "organization" : role}'`,
                )
            )
                return;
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

async function props() {
    return evaluate(
        "JSON.parse(document.querySelector('script[data-page]').textContent).props",
    );
}
async function status(path) {
    return evaluate(
        `fetch(${JSON.stringify(path)},{headers:{Accept:'text/html'}}).then(async r=>{await r.text();return r.status;})`,
    );
}
async function responsive(focus, name) {
    for (const width of [320, 390, 768, 1440]) {
        await send("Emulation.setDeviceMetricsOverride", {
            width,
            height: 900,
            deviceScaleFactor: 1,
            mobile: width < 768,
        });
        await evaluate(
            "Promise.all(document.getAnimations().map(a=>a.finished.catch(()=>{})))",
        );
        await new Promise((resolve) => setTimeout(resolve, 500));
        const geometry = await evaluate(
            "({width:innerWidth,scroll:document.documentElement.scrollWidth,wide:Array.from(document.querySelectorAll('main *')).map(el=>({tag:el.tagName,css:el.className,left:el.getBoundingClientRect().left,right:el.getBoundingClientRect().right,width:el.getBoundingClientRect().width})).filter(x=>x.left < -1 || x.right > 321).slice(0,20)})",
        );
        if (geometry.width !== width) {
            console.log(
                JSON.stringify(
                    await evaluate(
                        "({root:Array.from(document.querySelectorAll('body,#app,main,.sidebar,.topbar,.app-layout,.main-content')).map(el=>({tag:el.tagName,css:el.className,rect:JSON.stringify(el.getBoundingClientRect()),scroll:el.scrollWidth,client:el.clientWidth,transform:getComputedStyle(el).transform})),screen:screen.width,viewport:visualViewport.width})",
                    ),
                ),
            );
            lease();
            const diagnostic = await send("Page.captureScreenshot", {
                format: "png",
            });
            await writeFile(
                `/tmp/kardorost-phase136final-geometry-${crypto.randomUUID()}.png`,
                Buffer.from(diagnostic.data, "base64"),
                { flag: "wx" },
            );
        }
        assert.equal(geometry.width, width, JSON.stringify(geometry));
        await evaluate(
            "Promise.all(document.getAnimations().map(a=>a.finished.catch(()=>{})))",
        );
        assert(
            await evaluate(
                "document.documentElement.scrollWidth<=innerWidth+1",
            ),
            "No overflow " + width,
        );
        assert(
            await evaluate(
                "Array.from(document.querySelectorAll('[data-next-consultation-title], [data-next-session-title], [data-assignment-deadline-title], .consultation-card h3, .consultation-card .preserve-lines')).every(el=>{const r=document.createRange();r.selectNodeContents(el);return Array.from(r.getClientRects()).every(v=>v.left>=-1&&v.right<=innerWidth+1)})",
            ),
            "All action and assignment titles readable " + width,
        );
        if (width === 390) {
            await evaluate(
                `document.querySelector(${JSON.stringify(focus)})?.scrollIntoView({block:'center'})`,
            );
            await evaluate(
                "Promise.all(document.getAnimations().map(a=>a.finished.catch(()=>{})))",
            );
            lease();
            const shot = await send("Page.captureScreenshot", {
                format: "png",
            });
            await writeFile(
                `/tmp/kardorost-phase136final-${process.env.BROWSER_CAPTURE_PREFIX || ""}${name}-mobile.png`,
                Buffer.from(shot.data, "base64"),
                { flag: "wx" },
            );
        }
    }
}

const fixture = JSON.parse(readFileSync(fixtureConfig, "utf8"));
assert(password === fixture.password, "Own fixture credentials required");
const readonly = process.env.BROWSER_READONLY === "1";
function verify() {
    return JSON.parse(
        execFileSync(
            process.env.BROWSER_PHP_BINARY,
            ["/tmp/kardorost-phase136final-browser-verify.php"],
            { cwd: process.cwd(), env: process.env, encoding: "utf8" },
        ),
    );
}
async function home(expected, path = "/coach") {
    await goto(path);
    const p = await props();
    const card = p.next_submission_review;
    assert.equal(Object.keys(card).length, 8);
    assert.equal(card.id, expected);
    assert.equal(p.next_consultation.id, fixture.consultation);
    assert.equal(p.stats.courses, 22);
    for (const key of [
        "body",
        "feedback",
        "file_name",
        "file_path",
        "score",
        "download_url",
    ])
        assert(!Object.hasOwn(card, key));
    assert(!JSON.stringify(card).includes("PRIVATE-SOFTWARE-RESPONSE136"));
    const date = new Intl.DateTimeFormat("fa-IR", {
        dateStyle: "medium",
        timeStyle: "short",
        timeZone: "Asia/Tehran",
    }).format(new Date(card.submitted_at));
    assert(
        await evaluate(
            `document.querySelector('[data-coach-next-submission-review]').textContent.includes(${JSON.stringify(date)})`,
        ),
    );
    assert.equal(
        await evaluate(
            "!!window.reviewTaskInjected || !!window.reviewNameInjected || !!window.reviewBodyInjected",
        ),
        false,
    );
    return card;
}
const initial = verify();
try {
    await send("Emulation.setTimezoneOverride", {
        timezoneId: "America/New_York",
    });
    await login("coach");
    if (!readonly) {
        assert.equal(
            initial.reviewed,
            false,
            "Completed fixture must use BROWSER_READONLY=1",
        );
        const card = await home(fixture.target, "/coach?q=NO-MATCH136&page=3");
        assert.equal((await props()).courses.length, 0);
        assert.equal(card.version, 2);
        assert.equal(card.title, fixture.title);
        assert.equal(
            card.url,
            `/teaching/${fixture.course}?cohort=${fixture.cohort}&tab=assignments#submission-${fixture.target}`,
        );
        await responsive(
            "[data-coach-next-submission-review]",
            "pending-response",
        );
        await evaluate(
            "document.querySelector('[data-coach-next-submission-link]').click()",
        );
        await until(
            `location.pathname==='/teaching/${fixture.course}' && !!document.getElementById('submission-${fixture.target}') && document.querySelector('nav.learning-tabs [aria-pressed=true]').textContent.includes('تمرین')`,
        );
        assert.equal(
            await evaluate("location.hash"),
            `#submission-${fixture.target}`,
        );
        await goto(card.url);
        const teaching = await props();
        assert.equal(teaching.cohort.id, fixture.cohort);
        assert.equal(teaching.initial_tab, "assignments");
        assert(
            teaching.submissions.some(
                (s) => s.id === fixture.target && s.version === 2,
            ),
        );
        await responsive(`#submission-${fixture.target}`, "selected-response");
        lease();
        await evaluate(
            `document.querySelector('#submission-${fixture.target} > button.btn').click()`,
        );
        await until(
            `!!document.querySelector('#submission-${fixture.target} form')`,
        );
        await fill(
            `#submission-${fixture.target} form input[type=number]`,
            "0",
        );
        await fill(
            `#submission-${fixture.target} form textarea`,
            "بازخورد صفر صرفاً آزمایشی۱۳۶",
        );
        await submit(`#submission-${fixture.target} form`);
        await until(
            "document.body.innerText.includes('بازخورد ذخیره شد و دانشجو اعلان دریافت کرد.')",
        );
        await networkIdle();
        assert.equal(verify().reviewed, true);
    } else assert.equal(initial.reviewed, true);
    await home(fixture.next);
    await responsive("[data-coach-next-submission-review]", "next-response");
    const after = verify();
    assert.equal(after.new_reviews, 1);
    assert.equal(after.new_audits, 1);
    assert.equal(after.new_notifications, 1);
    await login("coach", process.env.BROWSER_OTHER_COACH_PHONE);
    await goto("/coach");
    assert.equal((await props()).next_submission_review.id, fixture.foreign);
    await login("coach", process.env.BROWSER_ZERO_COACH_PHONE);
    await goto("/coach");
    assert.equal((await props()).next_submission_review, null);
    assert.equal(
        await evaluate(
            "!!document.querySelector('[data-coach-next-submission-review]')",
        ),
        false,
    );
    for (const role of ["student", "org_admin", "admin"]) {
        await login(role);
        assert.equal(await status("/coach"), 403);
    }
    assert.deepEqual(verify(), after);
    if (readonly) assert.deepEqual(after, initial);
    assert.equal(externalRequests.length, 0);
    assert.deepEqual(exceptions, []);
    delete after.whole_mutable_hashes;
    console.log(
        JSON.stringify({
            ...after,
            readonly,
            widths: [320, 390, 768, 1440],
            external_requests: 0,
            metadata_fields: 8,
            actual_review_this_run: !readonly,
            actual_internal_Link_and_selected_cohort_checked_this_run:
                !readonly,
            other_coach_only_own_response: true,
            zero_coach_no_sample: true,
            foreign_roles403: 3,
            tehran_dates_in_new_york_browser: true,
            script_rendered_as_text: true,
        }),
    );
} finally {
    socket.close();
    await fetch("http://127.0.0.1:9222/json/close/" + target.id);
}
