import { execFileSync } from "node:child_process";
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
    new URL(base).port === "8046" &&
        process.env.DB_DATABASE ===
            "/tmp/kardorost-content-series-browser.sqlite" &&
        process.env.BROWSER_PHP_BINARY,
    "Owned four-user series fixture only",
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
async function screenshot(path) {
    await send("Emulation.setDeviceMetricsOverride", {
        width: 390,
        height: 900,
        deviceScaleFactor: 1,
        mobile: true,
    });
    await until("innerWidth===390");
    await send("Emulation.resetPageScaleFactor");
    await evaluate("document.documentElement.dataset.qaScreenshot='previous'");
    await send("Page.reload");
    await until(
        "document.readyState==='complete' && !!document.documentElement && !!document.querySelector('main') && document.documentElement.dataset.qaScreenshot!=='previous'",
    );
    await evaluate("document.fonts.ready");
    await evaluate(
        "(()=>{const editor=document.querySelector('[data-content-series-editor]');if(editor)editor.scrollIntoView({block:'center'});else window.scrollTo(0,0)})()",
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

const seriesSlug = "software-series95",
    alphaSlug = "software-alpha95",
    betaSlug = "software-beta95",
    alphaTitle = "مقاله الف صرفاً آزمایشی۹۵",
    betaTitle = "مقاله ب صرفاً آزمایشی۹۵",
    seriesTitle = "<img src=x onerror=window.seriesXss=1> مجموعه آزمایشی۹۵ %_",
    publicBody = "معرفی عمومی آزمایشی۹۵ <img src=x onerror=window.seriesXss=1>",
    privateTitle = "مجموعه خصوصی پایانی۹۵",
    privateAlpha = "مقاله خصوصی الف۹۵";
const code = String.raw`require 'vendor/autoload.php';$app=require 'bootstrap/app.php';$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();if(\App\Models\User::count()!==4||\App\Models\User::where('name','like','بررسی مجموعه صرفاً آزمایشی %')->count()!==4||\App\Models\ContentRedirect::count()||\App\Models\ContentPage::count()>3||\App\Models\ContentPage::whereNotIn('slug',['software-series95','software-alpha95','software-beta95'])->exists()){throw new RuntimeException('Preserve unrelated native series data.');}$empty=[];foreach(['payments','enrollments','lesson_progress','learning_reward_events','certificate_requests','course_certificates']as$table){$empty[$table]=\Illuminate\Support\Facades\DB::table($table)->count();if($empty[$table]){throw new RuntimeException('No financial, learning completion, reward or credential data may be created by this reading-only workflow.');}}$hash=fn($r)=>hash('sha256',json_encode($r->getAttributes(),JSON_THROW_ON_ERROR));$pages=\App\Models\ContentPage::orderBy('id')->get()->mapWithKeys(fn($p)=>[$p->slug=>['id'=>$p->id,'kind'=>$p->kind,'revision'=>$p->revision,'available'=>$p->available,'draft'=>$p->draft,'hash'=>$hash($p),'publications'=>$p->publications()->orderBy('number')->get()->map(fn($v)=>['number'=>$v->number,'definition'=>$v->definition,'hash'=>$hash($v)])->all(),'schedules'=>$p->schedules()->orderBy('id')->get()->map(fn($v)=>['status'=>$v->status,'definition'=>$v->definition,'hash'=>$hash($v)])->all()]]);$audit=\App\Models\AuditEvent::where('subject_type','content_page')->orderBy('id')->get()->map($hash)->all();echo json_encode(['pages'=>$pages,'audit_hash'=>hash('sha256',json_encode($audit,JSON_THROW_ON_ERROR)),'empty_related_tables'=>$empty],JSON_THROW_ON_ERROR);`;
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
function page(slug = seriesSlug) {
    return state().pages[slug];
}
function complete(s) {
    const p = s.pages[seriesSlug],
        a = s.pages[alphaSlug],
        b = s.pages[betaSlug];
    return (
        p?.publications.length === 2 &&
        p.draft.title === privateTitle &&
        JSON.stringify(p.draft.article_slugs) === JSON.stringify([betaSlug]) &&
        p.schedules.length === 1 &&
        p.schedules[0].status === "cancelled" &&
        a?.available &&
        a.publications.length === 1 &&
        a.draft.title === privateAlpha &&
        b?.publications.length === 1
    );
}
async function editor(slug = seriesSlug) {
    await goto("/admin/content/" + page(slug).id);
}
async function save(slug = seriesSlug) {
    await submit("[data-content-draft]");
    await networkIdle();
    await editor(slug);
}
async function publish(slug) {
    await editor(slug);
    await click("[data-content-publish]");
    await editor(slug);
}
async function setList(values) {
    while (
        await evaluate(
            "document.querySelectorAll('[data-series-article-row]').length>0",
        )
    )
        await click('[data-series-remove="0"]');
    for (const [i, slug] of values.entries()) {
        await click("[data-series-add]");
        await fill("[name=content_series_article_" + i + "]", slug);
    }
}
async function create(kind, slug, title, slugs = []) {
    await goto("/admin/content");
    await evaluate(
        "document.querySelector('[data-content-create]').closest('details').open=true",
    );
    for (const [name, value] of Object.entries({
        kind,
        slug,
        title,
        excerpt: "خلاصه عمومی صرفاً آزمایشی۹۵",
        body: kind === "series" ? publicBody : "متن عمومی مقاله آزمایشی۹۵",
    }))
        await fill("[data-content-create] [name=" + name + "]", value);
    if (kind === "series") await setList(slugs);
    if (slug === alphaSlug)
        await fill("[name=content_byline]", "نویسنده مقاله الف۹۵");
    await submit("[data-content-create]");
    await networkIdle();
    assert(page(slug));
    await editor(slug);
}
async function publicOrder(titles) {
    await goto("/series/" + seriesSlug);
    assert.deepEqual(
        await evaluate(
            "Array.from(document.querySelectorAll('[data-public-series-item] h3 a')).map(e=>e.textContent)",
        ),
        titles,
    );
    assert.equal(await evaluate("window.seriesXss||0"), 0);
    assert.equal(
        await evaluate(
            "!!document.querySelector('.public-heading img,.public-prose img')",
        ),
        false,
    );
}
async function schedule() {
    await editor();
    const parts = Object.fromEntries(
        new Intl.DateTimeFormat("en-US-u-ca-persian", {
            year: "numeric",
            month: "numeric",
            day: "numeric",
            timeZone: "Asia/Tehran",
        })
            .formatToParts(new Date(Date.now() + 2 * 86400000))
            .map((p) => [p.type, p.value]),
    );
    for (const [prefix, key] of [
        ["سال", "year"],
        ["ماه", "month"],
        ["روز", "day"],
    ])
        await fill(
            `select[aria-label="${prefix} انتشار محتوا"]`,
            String(Number(parts[key])),
        );
    await fill("[name=content_schedule_time]", "13:00");
    await click("[name=content_schedule_reviewed]");
    await submit("[data-content-schedule]");
    await networkIdle();
    await editor();
}
let visibilityExercised = false;
try {
    lease();
    const initial = state(),
        replay = complete(initial);
    await login("admin");
    if (!replay) {
        for (const [slug, title] of [
            [alphaSlug, alphaTitle],
            [betaSlug, betaTitle],
        ]) {
            if (!page(slug)) await create("article", slug, title);
            if (!page(slug).publications.length) await publish(slug);
        }
        if (!page())
            await create("series", seriesSlug, seriesTitle, [
                betaSlug,
                alphaSlug,
            ]);
        if (!page().publications.length) {
            assert.equal(await status("/series/" + seriesSlug), 404);
            await publish(seriesSlug);
        }
        if (page().publications.length === 1) {
            const first = page().publications[0],
                articles = [
                    page(alphaSlug).publications,
                    page(betaSlug).publications,
                ];
            await editor();
            const before = state();
            const list = page().draft.article_slugs;
            await fill("[name=content_series_article_1]", list[0]);
            await submit("[data-content-draft]");
            await networkIdle();
            assert.deepEqual(state(), before);
            assert(
                await evaluate(
                    "!!document.querySelector('[data-content-draft] [role=alert]')",
                ),
            );
            await editor();
            const preview = state();
            if (
                JSON.stringify(page().draft.article_slugs) ===
                JSON.stringify([betaSlug, alphaSlug])
            )
                await click('[data-series-up="1"]');
            assert.deepEqual(
                await evaluate(
                    "Array.from(document.querySelectorAll('[data-content-series-preview] bdi')).slice(0,2).map(e=>e.textContent)",
                ),
                ["/journal/" + alphaSlug, "/journal/" + betaSlug],
            );
            assert.deepEqual(state(), preview);
            await save();
            await publicOrder([betaTitle, alphaTitle]);
            await publish(seriesSlug);
            assert.equal(page().publications.length, 2);
            assert.deepEqual(page().publications[0], first);
            assert.deepEqual(
                [page(alphaSlug).publications, page(betaSlug).publications],
                articles,
            );
        }
        if (!page().schedules.length) {
            await editor();
            await setList([betaSlug, alphaSlug]);
            await save();
            await publicOrder([alphaTitle, betaTitle]);
            await schedule();
            assert.equal(page().schedules[0].status, "pending");
        }
        if (page().draft.title !== privateTitle) {
            const frozen = page().schedules[0].definition;
            await editor();
            await fill("[name=title]", privateTitle);
            await fill("[name=body]", "معرفی خصوصی پایانی۹۵");
            await setList([betaSlug]);
            await save();
            assert.equal(page().schedules[0].status, "cancelled");
            assert.deepEqual(page().schedules[0].definition, frozen);
        }
        if (page(alphaSlug).draft.title !== privateAlpha) {
            await editor(alphaSlug);
            await fill("[name=title]", privateAlpha);
            await save(alphaSlug);
        }
        const seriesPublications = page().publications;
        if (page(alphaSlug).available) {
            await editor(alphaSlug);
            await click("[data-content-visibility]");
            await editor(alphaSlug);
            assert.equal(page(alphaSlug).available, false);
            visibilityExercised = true;
        }
        await publicOrder([betaTitle]);
        assert.equal(
            await evaluate(
                "document.querySelectorAll('[data-series-unavailable]').length",
            ),
            1,
        );
        assert.equal(
            await evaluate(
                `document.body.innerText.includes(${JSON.stringify(alphaTitle)})||document.body.innerText.includes(${JSON.stringify(privateAlpha)})||document.body.innerText.includes('نویسنده مقاله الف۹۵')`,
            ),
            false,
        );
        assert.equal(
            await evaluate(
                "document.querySelector('[data-public-series-item]').querySelector('a')===null",
            ),
            true,
        );
        await editor(alphaSlug);
        await click("[data-content-visibility]");
        await editor(alphaSlug);
        assert.equal(page(alphaSlug).available, true);
        assert.deepEqual(page().publications, seriesPublications);
    }
    const frozen = state();
    assert(complete(frozen));
    assert.deepEqual(page().publications[0].definition.article_slugs, [
        betaSlug,
        alphaSlug,
    ]);
    assert.deepEqual(page().publications[1].definition.article_slugs, [
        alphaSlug,
        betaSlug,
    ]);
    assert.deepEqual(page().schedules[0].definition.article_slugs, [
        betaSlug,
        alphaSlug,
    ]);
    assert(Object.values(frozen.empty_related_tables).every((n) => n === 0));
    await publicOrder([alphaTitle, betaTitle]);
    assert.equal(
        await evaluate("document.querySelector('h1').textContent"),
        seriesTitle,
    );
    assert.equal(
        await evaluate(
            `document.body.innerText.includes(${JSON.stringify(privateTitle)})||document.body.innerText.includes(${JSON.stringify(privateAlpha)})||document.body.innerText.includes('معرفی خصوصی پایانی۹۵')||document.body.innerText.includes('بررسی مجموعه صرفاً آزمایشی')`,
        ),
        false,
    );
    await responsive();
    await screenshot("/tmp/kardorost-series95-detail-mobile.png");
    await goto("/series");
    assert.equal(
        await evaluate(
            "document.querySelectorAll('[data-public-series-card]').length",
        ),
        1,
    );
    assert.equal(
        await evaluate(
            "document.querySelector('[data-public-series-card] h2').textContent",
        ),
        seriesTitle,
    );
    assert.equal(
        await evaluate(
            "!!document.querySelector('[data-public-series-card] img')",
        ),
        false,
    );
    await responsive();
    await screenshot("/tmp/kardorost-series95-catalogue-mobile.png");
    await fill("[name=q]", "%_");
    await submit("form.public-filter");
    await networkIdle();
    assert.equal(
        await evaluate(
            "document.querySelectorAll('[data-public-series-card]').length",
        ),
        1,
    );
    assert.equal(
        await evaluate("document.querySelector('meta[name=robots]').content"),
        "noindex, follow",
    );
    assert.equal(
        await evaluate(
            "new URL(document.querySelector('link[rel=canonical]').href).pathname",
        ),
        "/series",
    );
    for (const role of ["student", "coach", "organization"]) {
        await login(role);
        assert.equal(await status("/admin/content/" + page().id), 403);
        lease();
        assert.equal(
            await evaluate(
                `fetch('/admin/content',{method:'POST',headers:{Accept:'application/json','Content-Type':'application/json'},body:JSON.stringify({kind:'series',slug:'unauthorized-series95',definition:{title:'غيرمجاز',excerpt:'غيرمجاز',body:'غيرمجاز',article_slugs:[${JSON.stringify(alphaSlug)}]}})}).then(async r=>{await r.text();return r.status})`,
            ),
            403,
        );
        await goto("/series");
        await responsive();
    }
    await login("admin");
    await editor();
    assert(
        await evaluate(
            "document.querySelector('[data-content-series-editor]').innerText.includes('متن هر مقاله از آخرین انتشار عمومی آن خوانده می‌شود.')",
        ),
    );
    assert.deepEqual(
        await evaluate(
            "Array.from(document.querySelectorAll('[data-content-series-editor] input')).map(e=>e.value)",
        ),
        [betaSlug],
    );
    assert.equal(
        await evaluate("document.querySelector('[name=title]').value"),
        privateTitle,
    );
    assert(
        await evaluate(
            "document.querySelector('[data-series-up=\"0\"]').disabled && document.querySelector('[data-series-down=\"0\"]').disabled",
        ),
    );
    await responsive();
    await screenshot("/tmp/kardorost-series95-editor-mobile.png");
    await editor(alphaSlug);
    assert.equal(
        await evaluate(
            "!!document.querySelector('[data-content-series-editor]')",
        ),
        false,
    );
    assert.equal(
        await evaluate("document.querySelector('[name=title]').value"),
        privateAlpha,
    );
    assert.deepEqual(state(), frozen);
    assert.deepEqual(exceptions, []);
    assert.deepEqual(externalRequests, []);
    console.log(
        JSON.stringify({
            result: "passed",
            completed_replay: replay,
            positive_ordered_publications_executed: !replay,
            article_publications: [1, 1],
            series_publications: 2,
            cancelled_schedule: 1,
            article_visibility_fallback_exercised: visibilityExercised,
            private_drafts_not_public: true,
            zero_financial_learning_reward_or_credential_rows: true,
            three_rolesGETPOST403: true,
            widths: [320, 390, 768, 1440],
            external_requests: 0,
        }),
    );
} finally {
    socket.close();
    await fetch("http://127.0.0.1:9222/json/close/" + target.id);
}
