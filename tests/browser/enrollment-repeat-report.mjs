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
    new URL(base).port === "8067" &&
        process.env.DB_DATABASE ===
            "/tmp/kardorost-phase118-repeat-browser.sqlite" &&
        process.env.BROWSER_PHP_BINARY,
    "Owned forty-nine-user phase118 member fixture only",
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
        assert(
            await evaluate(
                "Array.from(document.querySelectorAll('[data-coach-course-row]')).every(row=>{const title=row.querySelector('.grow');return title&&title.getBoundingClientRect().width>=row.getBoundingClientRect().width*.6})",
            ),
            "Readable coach course titles at " + width,
        );
        assert(
            await evaluate(
                "Array.from(document.querySelectorAll('[data-learning-row]')).every(row=>{const summary=row.querySelector('.enrollment-summary'),title=summary?.querySelector('.grow'),actions=row.querySelector('.enrollment-actions');return summary&&title&&actions&&title.getBoundingClientRect().width>=summary.getBoundingClientRect().width*.6&&(!actions.children.length||actions.getBoundingClientRect().top>=summary.getBoundingClientRect().bottom-1)})",
            ),
            "Readable learning title and actions below summary at " + width,
        );
        assert(
            await evaluate(
                "(()=>{const icon=document.querySelector('.art-label svg'),label=document.querySelector('.art-label');if(!icon||!label)return true;const r=icon.getBoundingClientRect(),l=label.getBoundingClientRect();return r.width>=16&&r.width<=18&&r.height>=16&&r.height<=18&&l.height<50})()",
            ),
            "Welcome label icon stays compact at " + width,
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
async function screenshot(path, reload = true, focus = "[data-course-create]") {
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

const config = JSON.parse(
    readFileSync("/tmp/kardorost-phase118-browser-config.json", "utf8"),
);
const code = String.raw`require 'vendor/autoload.php';$app=require 'bootstrap/app.php';$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();if(config('database.connections.sqlite.database')!=='/tmp/kardorost-phase118-repeat-browser.sqlite'||\App\Models\User::count()!==49||\App\Models\Enrollment::count()!==61||\App\Models\Course::count()!==3)throw new RuntimeException('Only owned report118 fixture');$cfg=json_decode(file_get_contents('/tmp/kardorost-phase118-browser-config.json'),true);$ind=[];foreach(array_keys($cfg['independent'])as$t){$q=\Illuminate\Support\Facades\DB::table($t);if($t==='role_user')$q->orderBy('user_id')->orderBy('role_id');elseif($t==='organization_user')$q->orderBy('organization_id')->orderBy('user_id');else$q->orderBy('id');if($t==='audit_events')$q->where('subject_type','!=','enrollment_repeat_report');$ind[$t]=hash('sha256',json_encode($q->get()->all(),JSON_THROW_ON_ERROR));}$audits=\App\Models\AuditEvent::where('subject_type','enrollment_repeat_report')->orderBy('id')->get()->map(fn($e)=>$e->getAttributes())->all();echo json_encode(['hashes'=>$ind,'audits'=>$audits],JSON_THROW_ON_ERROR);`;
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
const initial = state();
assert.deepEqual(initial.hashes, config.independent);
let actor = config.users[2];
const expected = [];
const filters = { from: config.from, to: config.to, status: "all" };
const route = "/admin/reports/enrollment-repeat";
function projection(a) {
    return {
        actor_id: a.actor_id,
        action: a.action,
        metadata:
            typeof a.metadata === "string"
                ? JSON.parse(a.metadata)
                : a.metadata,
    };
}
function audit(kind, rows, f = filters) {
    expected.push({
        actor_id: actor,
        action: "enrollment_repeat." + kind,
        metadata: {
            ...f,
            formula: "enrollment_repeat_v1",
            [kind === "viewed" ? "accounts" : "rows"]: rows,
        },
    });
}
function verify() {
    const now = state();
    assert.deepEqual(now.hashes, config.independent);
    assert.deepEqual(
        now.audits.slice(0, initial.audits.length),
        initial.audits,
    );
    assert.deepEqual(now.audits.map(projection), [
        ...initial.audits.map(projection),
        ...expected,
    ]);
}
function expectedRows(status = "all") {
    let rows = config.eligible.map((r) => ({ ...r }));
    if (status !== "all")
        rows = rows.filter(
            (r) =>
                r.status === status ||
                (r.id === config.users[0] && status === "active"),
        );
    return rows.sort((a, b) =>
        a.id === config.users[0]
            ? -1
            : b.id === config.users[0]
              ? 1
              : b.id - a.id,
    );
}
function check(p, rows, total, records, repeated, page = 1) {
    assert.deepEqual(p.filters, filters);
    assert.equal(p.summary.accounts, total);
    assert.equal(p.summary.records, records);
    assert.equal(p.summary.repeated_accounts, repeated);
    assert.equal(
        p.summary.repeat_percent,
        total ? Math.round((repeated * 10000) / total) / 100 : null,
    );
    assert.equal(p.records.total, total);
    assert.equal(p.records.per_page, 20);
    assert.equal(p.records.current_page, page);
    assert.deepEqual(
        p.records.data.map((r) => r.id),
        rows.map((r) => r.id),
    );
    for (const r of p.records.data) {
        assert.deepEqual(
            Object.keys(r).sort(),
            [
                "id",
                "name",
                "phone",
                "records_count",
                "courses_count",
                "first_enrollment_at",
                "last_enrollment_at",
                "is_repeat",
            ].sort(),
        );
        assert(
            /T.*[+]03:30$/.test(r.first_enrollment_at) &&
                /T.*[+]03:30$/.test(r.last_enrollment_at),
            "Report timestamps carry the Tehran offset",
        );
        assert.equal(
            r.is_repeat,
            config.eligible.find((x) => x.id === r.id).is_repeat,
        );
    }
}
async function navigate(page, total) {
    lease();
    await goto(route + "?" + new URLSearchParams({ ...filters, page }));
    audit("viewed", total);
    return evaluate(
        "JSON.parse(document.querySelector('script[data-page]').textContent).props",
    );
}
async function props(total) {
    lease();
    const p = await evaluate(
        `(async()=>{const r=await fetch(location.href,{headers:{'X-Inertia':'true','X-Inertia-Version':JSON.parse(document.querySelector('script[data-page]').textContent).version,Accept:'application/json'}});if(!r.ok)throw Error('Report data '+r.status);return(await r.json()).props})()`,
    );
    audit("viewed", total);
    return p;
}
async function geometry() {
    await responsive();
    for (const width of [320, 390, 768, 1440]) {
        await send("Emulation.setDeviceMetricsOverride", {
            width,
            height: 900,
            deviceScaleFactor: 1,
            mobile: width < 768,
        });
        await evaluate(
            "new Promise(r=>requestAnimationFrame(()=>requestAnimationFrame(r)))",
        );
        assert(
            await evaluate(
                "Array.from(document.querySelectorAll('.repeat-account-heading')).every(row=>row.querySelector('.grow').getBoundingClientRect().width>=row.getBoundingClientRect().width*.6)",
            ),
            "Readable account name at " + width,
        );
    }
}
function csvRows(text) {
    const rows = [];
    let row = [],
        cell = "",
        quoted = false;
    for (let i = 0; i < text.length; i++) {
        const c = text[i];
        if (c === '"') {
            if (quoted && text[i + 1] === '"') {
                cell += '"';
                i++;
            } else quoted = !quoted;
        } else if (c === "," && !quoted) {
            row.push(cell);
            cell = "";
        } else if (c === "\n" && !quoted) {
            row.push(cell.replace(/\r$/, ""));
            rows.push(row);
            row = [];
            cell = "";
        } else cell += c;
    }
    if (cell || row.length) {
        row.push(cell);
        rows.push(row);
    }
    return rows;
}
async function exportCsv(total, f = filters) {
    lease();
    const data = await evaluate(
        `(async()=>{const r=await fetch(${JSON.stringify(route + "/export?" + new URLSearchParams(f))});const b=new Uint8Array(await r.arrayBuffer());return {status:r.status,contentType:r.headers.get('content-type'),cache:r.headers.get('cache-control'),robots:r.headers.get('x-robots-tag'),prefix:Array.from(b.slice(0,3)),text:new TextDecoder().decode(b.slice(3))}})()`,
    );
    assert.equal(data.status, 200);
    assert.equal(data.contentType, "text/csv; charset=UTF-8");
    assert.equal(data.cache, "no-store, private");
    assert.equal(data.robots, "noindex, nofollow");
    assert.deepEqual(data.prefix, [239, 187, 191]);
    const rows = csvRows(data.text);
    assert.equal(rows.length, total + 1);
    audit("export_prepared", total, f);
    return rows;
}
try {
    await send("Emulation.setTimezoneOverride", { timezoneId: "UTC" });
    await login("admin");
    let p = await navigate(1, 43);
    const rows = expectedRows();
    check(p, rows.slice(0, 20), 43, 45, 15);
    assert(
        await evaluate(
            `(()=>{const expected=new Intl.DateTimeFormat('fa-IR',{dateStyle:'medium',timeStyle:'short',timeZone:'Asia/Tehran'}).format(new Date(${JSON.stringify(config.to + "T00:00:00+03:30")}));return document.querySelector('.repeat-account p.caption').textContent.includes(expected)})()`,
        ),
        "Midnight Tehran stays midnight in a UTC browser",
    );
    verify();
    assert.equal(p.records.next_page_url.includes("status=all"), true);
    assert(
        await evaluate(
            "document.querySelector('[data-repeat-definition]').textContent.includes('خرید قطعی')",
        ),
    );
    assert.equal(await evaluate("window.repeatXss||0"), 0);
    await geometry();
    await screenshot(
        "/tmp/kardorost-phase118-final-repeat-metrics-mobile.png",
        false,
        ".repeat-metrics",
    );
    await screenshot(
        "/tmp/kardorost-phase118-final-repeat-accounts-mobile.png",
        false,
        ".repeat-account",
    );
    await click(".finance-pagination a:last-of-type");
    audit("viewed", 43);
    await until("new URLSearchParams(location.search).get('page')==='2'");
    p = await props(43);
    check(p, rows.slice(20, 40), 43, 45, 15, 2);
    verify();
    p = await navigate(3, 43);
    check(p, rows.slice(40), 43, 45, 15, 3);
    p = await navigate(999, 43);
    check(p, [], 43, 45, 15, 999);
    assert(
        await evaluate("!!document.querySelector('[data-repeat-first-page]')"),
    );
    verify();
    p = await navigate(1, 43);
    await fill("[name=repeat_status]", "pending_payment");
    await submit("[data-repeat-filters]");
    const pending = expectedRows("pending_payment");
    filters.status = "pending_payment";
    audit("viewed", pending.length);
    await networkIdle();
    p = await props(pending.length);
    check(
        p,
        pending,
        pending.length,
        pending.length,
        pending.filter((r) => r.is_repeat).length,
    );
    verify();
    await geometry();
    await screenshot(
        "/tmp/kardorost-phase118-final-repeat-filtered-mobile.png",
        false,
        ".repeat-metrics",
    );
    const selected = await exportCsv(pending.length);
    assert.deepEqual(
        selected.slice(1).map((r) => Number(r[0])),
        pending.map((r) => r.id).sort((a, b) => a - b),
    );
    verify();
    filters.status = "all";
    p = await navigate(1, 43);
    const all = await exportCsv(43);
    assert.deepEqual(
        all.slice(1).map((r) => Number(r[0])),
        config.eligible.map((r) => r.id).sort((a, b) => a - b),
    );
    assert.equal(
        all.find((r) => Number(r[0]) === config.eligible.at(-1).id)[1],
        "'=SUM(1+1)",
    );
    verify();
    const parts = await evaluate(
        `(()=>{const f=new Intl.DateTimeFormat('fa-IR-u-ca-persian-nu-latn',{year:'numeric',month:'numeric',day:'numeric',timeZone:'UTC'});return Object.fromEntries(f.formatToParts(new Date(${JSON.stringify(config.empty_from + "T12:00:00Z")})).filter(p=>['year','month','day'].includes(p.type)).map(p=>[p.type,Number(p.value)]))})()`,
    );
    for (const label of ["شروع بازه", "پایان بازه"])
        for (const [part, fa] of [
            ["year", "سال"],
            ["month", "ماه"],
            ["day", "روز"],
        ])
            await fill(`[aria-label="${fa} ${label}"]`, String(parts[part]));
    await submit("[data-repeat-filters]");
    filters.from = config.empty_from;
    filters.to = config.empty_to;
    audit("viewed", 0);
    await networkIdle();
    p = await props(0);
    check(p, [], 0, 0, 0);
    assert.equal(
        await evaluate(
            "document.querySelector('[data-repeat-percent]').textContent.trim()",
        ),
        "—",
    );
    await geometry();
    await screenshot(
        "/tmp/kardorost-phase118-final-repeat-empty-mobile.png",
        false,
        ".repeat-metrics",
    );
    await exportCsv(0);
    verify();
    lease();
    assert.equal(
        await evaluate(
            `(async()=>{const r=await fetch(${JSON.stringify(route + "?from=2026-02-30&to=2026-03-03")},{headers:{Accept:'application/json'}});await r.text();return r.status})()`,
        ),
        422,
    );
    verify();
    await login("admin", "09121234566");
    actor = config.users[6];
    filters.from = config.from;
    filters.to = config.to;
    p = await navigate(1, 43);
    check(p, rows.slice(0, 20), 43, 45, 15);
    verify();
    for (const role of ["student", "coach", "organization"]) {
        await login(
            role,
            role === "organization"
                ? process.env.BROWSER_ORGANIZATION_PHONE
                : undefined,
        );
        assert.equal(await status(route), 403);
        assert.equal(await status(route + "/export"), 403);
        if (role === "student")
            for (const id of config.service_enrollments)
                assert.equal(await status("/learning/" + id), 200);
        verify();
    }
    assert.deepEqual(externalRequests, []);
    assert.deepEqual(exceptions, []);
    console.log(
        JSON.stringify({
            result: "passed",
            synthetic_users: 49,
            period_accounts: 43,
            period_records: 45,
            repeated_accounts: 15,
            repeat_percent: 34.88,
            pages: [20, 20, 3],
            status_filter_and_live_Jalali_empty_period: true,
            zero_denominator_null_and_dash: true,
            CSV_all43_filtered_and_empty_formula_escaped: true,
            new_view_audits: expected.filter((e) =>
                e.action.endsWith(".viewed"),
            ).length,
            new_export_preparations: expected.filter((e) =>
                e.action.endsWith(".export_prepared"),
            ).length,
            prior_audits_preserved: initial.audits.length,
            independent_hashes: 25,
            roles_GET_export403: 3,
            external_requests: 0,
            viewports: [320, 390, 768, 1440],
            actual_funds_or_official_credentials: false,
            no_migration_reset_or_deadline_changes: true,
        }),
    );
} finally {
    await send("Page.close");
    socket.close();
}
