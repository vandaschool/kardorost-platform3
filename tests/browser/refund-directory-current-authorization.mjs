import { execFileSync } from "node:child_process";
import { readFileSync } from "node:fs";
import assert from "node:assert/strict";
import { writeFile } from "node:fs/promises";
const base = process.env.BROWSER_BASE_URL;
const password = process.env.BROWSER_PASSWORD;
const fixturePort = "8095";
const fixtureDatabase = "/tmp/kardorost-phase141-refund-proof-browser.sqlite";
const fixtureConfig = "/tmp/kardorost-phase141-browser-config.json";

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
    "Owned phase141 software-only proof fixture only",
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
                `/tmp/kardorost-phase142-geometry-${crypto.randomUUID()}.png`,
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
                "Array.from(document.querySelectorAll('.refund-history h3, .refund-history .preserve-lines')).every(el=>{const r=document.createRange();r.selectNodeContents(el);return Array.from(r.getClientRects()).every(v=>v.left>=-1&&v.right<=innerWidth+1)})",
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
                `/tmp/kardorost-phase142-${process.env.BROWSER_CAPTURE_PREFIX || ""}${name}-mobile.png`,
                Buffer.from(shot.data, "base64"),
                { flag: "wx" },
            );
        }
    }
}

const fixture = JSON.parse(readFileSync(fixtureConfig, "utf8"));
assert.equal(password, fixture.password);
function verify() {
    return JSON.parse(
        execFileSync(
            process.env.BROWSER_PHP_BINARY,
            ["/tmp/kardorost-phase141-browser-verify.php"],
            { cwd: process.cwd(), env: process.env, encoding: "utf8" },
        ),
    );
}
async function data() {
    const p = await props();
    assert.equal(await evaluate("document.documentElement.dir"), "rtl");
    assert.equal(await evaluate("!!window.refundInjected"), false);
    return p;
}
function masked(p) {
    for (const row of p.rows.data) {
        assert.equal(row.destination, null);
        assert.equal(Object.hasOwn(row, "file_path"), false);
        assert.equal(Object.hasOwn(row, "file_hash"), false);
        assert.equal(Object.hasOwn(row, "transfer_key"), false);
    }
}
let initial;
try {
    initial = verify();
    await send("Emulation.setTimezoneOverride", {
        timezoneId: "America/New_York",
    });
    await login("student");
    await goto("/refunds");
    let p = await data();
    masked(p);
    assert.equal(p.admin, false);
    assert.equal(p.status, "all");
    assert.equal(p.rows.total, 1);
    assert.equal(p.rows.data[0].id, fixture.proofs.personal.id);
    assert.equal(p.rows.per_page, 12);
    assert.equal(p.candidates.per_page, 12);
    assert.equal(p.candidates.total, 0);
    const ownerPayment = p.rows.data[0].payment_id;
    const expectedDate = new Intl.DateTimeFormat("fa-IR", {
        dateStyle: "medium",
        timeZone: "Asia/Tehran",
    }).format(new Date(fixture.transfer_date + "T12:00:00+03:30"));
    assert(
        await evaluate(
            `document.querySelector('.refund-history').textContent.includes(${JSON.stringify(expectedDate)})`,
        ),
    );
    assert(
        await evaluate(
            `!!document.querySelector('a[href$="/refunds/${fixture.proofs.personal.id}/file"]')`,
        ),
    );
    await responsive(".refund-history", "personal-refund-history");
    await login("admin");
    await goto("/refunds?view=admin");
    p = await data();
    assert.equal(p.admin, true);
    assert.equal(p.status, "requested");
    assert.equal(p.rows.total, 0);
    assert.equal(p.candidates, null);
    lease();
    await evaluate(
        "(()=>{const el=document.querySelector('select');el.value='completed';el.dispatchEvent(new Event('change',{bubbles:true}));})()",
    );
    await until("location.search.includes('status=completed')");
    await networkIdle();
    await goto("/refunds?view=admin&status=completed");
    p = await data();
    masked(p);
    assert.equal(p.rows.total, 3);
    assert.equal(p.candidates, null);
    const foreignPayment = p.rows.data.find(
        (x) => x.id === fixture.proofs.foreign.id,
    ).payment_id;
    await responsive(".refund-history", "admin-refund-history");
    await goto("/refunds?view=admin&status=all&payment=" + foreignPayment);
    p = await data();
    masked(p);
    assert.equal(p.selected_payment, foreignPayment);
    assert.equal(p.rows.total, 1);
    assert.equal(p.rows.data[0].id, fixture.proofs.foreign.id);
    await goto("/refunds?view=admin&status=all&page=99");
    p = await data();
    assert.equal(p.rows.data.length, 0);
    assert.equal(p.rows.total, 3);
    for (const [role, phone, ownCount] of [
        ["coach", undefined, 0],
        ["org_admin", undefined, 0],
        ["student", "989121234704", 1],
    ]) {
        await login(role, phone);
        await goto("/refunds");
        p = await data();
        masked(p);
        assert.equal(p.rows.total, ownCount);
        assert.equal(p.candidates.total, 0);
        if (ownCount)
            assert.equal(p.rows.data[0].id, fixture.proofs.foreign.id);
        assert.equal(await status("/refunds?view=admin"), 403);
    }
    await login("student");
    assert.equal(await status("/refunds?payment=" + foreignPayment), 404);
    await goto("/refunds?payment=" + ownerPayment);
    p = await data();
    masked(p);
    assert.equal(p.selected_payment, ownerPayment);
    assert.equal(p.rows.data[0].id, fixture.proofs.personal.id);
    await networkIdle();
    const after = verify();
    assert.deepEqual(after, initial);
    assert.deepEqual(externalRequests, []);
    assert.deepEqual(exceptions, []);
    const { audit_rows, ...stable } = after;
    console.log(
        JSON.stringify({
            result: "passed",
            retained_phase141_factory_fixture: true,
            personal_owner_and_other_roles_scope: true,
            completed_destinations_masked: true,
            real_status_filter_and_payment_selection: true,
            foreign_personal_payment404_admin_mode_other_roles403: true,
            two_12_row_paginators_preserved: true,
            no_new_proof_invoice_or_audit_or_money_action: true,
            existing_audit_rows_preserved: audit_rows.length,
            widths: [320, 390, 768, 1440],
            Tehran_date_in_NewYork_timezone: true,
            script_execution: false,
            external_requests: 0,
            ...stable,
        }),
    );
} finally {
    await fetch("http://127.0.0.1:9222/json/close/" + target.id);
    socket.close();
}
