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
    new URL(base).port === "8045" &&
        process.env.DB_DATABASE ===
            "/tmp/kardorost-content-authors-browser.sqlite" &&
        process.env.BROWSER_PHP_BINARY,
    "Owned four-user authors fixture only",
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
                "(()=>{return Array.from(document.querySelectorAll('.public-heading h1,[data-public-author-card] h2')).every(h=>{const range=document.createRange();range.selectNodeContents(h);return Array.from(range.getClientRects()).every(r=>r.left>=-1&&r.right<=innerWidth+1)})})()",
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
        "document.documentElement.dataset.qaScreenshot!=='previous' && document.readyState==='complete' && !!document.querySelector('main')",
    );
    await evaluate("document.fonts.ready");
    await evaluate(
        "(()=>{const editor=document.querySelector('[data-content-author-editor]');if(editor)editor.scrollIntoView({block:'center'});else window.scrollTo(0,0)})()",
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

const authorSlug = "software-author93",
    articleSlug = "software-authored93",
    authorName = "<img src=x onerror=window.authorXss=1> نویسنده آزمایشی۹۳ %_",
    byline = "نام صریح مقاله آزمایشی۹۳",
    privateName = "نام خصوصی پایانی نویسنده۹۳",
    privateByline = "نام خصوصی پایانی مقاله۹۳";
const code = String.raw`require 'vendor/autoload.php';$app=require 'bootstrap/app.php';$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();if(\App\Models\User::count()!==4||\App\Models\User::where('name','like','بررسی کاتالوگ صرفاً آزمایشی %')->count()!==4||\App\Models\Payment::count()||\App\Models\Enrollment::count()||\App\Models\ContentRedirect::count()||\App\Models\ContentPage::count()>2||\App\Models\ContentPage::whereNotIn('slug',['software-author93','software-authored93'])->exists()){throw new RuntimeException('Preserve unrelated native authors data.');}$hash=fn($r)=>hash('sha256',json_encode($r->getAttributes(),JSON_THROW_ON_ERROR));$pages=\App\Models\ContentPage::orderBy('id')->get()->mapWithKeys(fn($p)=>[$p->slug=>['id'=>$p->id,'kind'=>$p->kind,'revision'=>$p->revision,'available'=>$p->available,'draft'=>$p->draft,'hash'=>$hash($p),'publications'=>$p->publications()->orderBy('number')->get()->map(fn($v)=>['number'=>$v->number,'definition'=>$v->definition,'hash'=>$hash($v)])->all(),'schedules'=>$p->schedules()->orderBy('id')->get()->map(fn($v)=>['status'=>$v->status,'definition'=>$v->definition,'hash'=>$hash($v)])->all()]]);$audit=\App\Models\AuditEvent::where('subject_type','content_page')->orderBy('id')->get()->map($hash)->all();echo json_encode(['pages'=>$pages,'audit_hash'=>hash('sha256',json_encode($audit,JSON_THROW_ON_ERROR)),'financial_rows'=>[\App\Models\Payment::count(),\App\Models\Enrollment::count()]],JSON_THROW_ON_ERROR);`;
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
function page(slug) {
    return state().pages[slug];
}
function complete(s) {
    const a = s.pages[authorSlug],
        p = s.pages[articleSlug];
    return (
        a?.publications.length === 1 &&
        a.available &&
        a.draft.title === privateName &&
        p?.publications.length === 3 &&
        p.draft.byline === privateByline &&
        !p.draft.author_slug &&
        p.schedules.length === 1 &&
        p.schedules[0].status === "cancelled"
    );
}
async function editor(slug = articleSlug) {
    await goto("/admin/content/" + page(slug).id);
}
async function save(slug = articleSlug) {
    await submit("[data-content-draft]");
    await networkIdle();
    await editor(slug);
}
async function publish(slug) {
    await editor(slug);
    await click("[data-content-publish]");
    await editor(slug);
}
async function create(kind, slug, title) {
    await goto("/admin/content");
    await evaluate(
        "document.querySelector('[data-content-create]').closest('details').open=true",
    );
    for (const [name, value] of Object.entries({
        kind,
        slug,
        title,
        excerpt: "خلاصه عمومی صرفاً آزمایشی۹۳",
        body: "معرفی عمومی صرفاً آزمایشی۹۳",
    }))
        await fill("[data-content-create] [name=" + name + "]", value);
    if (kind === "article") {
        await fill("[name=content_byline]", byline);
        await fill("[name=content_author_slug]", authorSlug);
    }
    await submit("[data-content-create]");
    await networkIdle();
    assert(page(slug));
    await editor(slug);
}
async function publicArticle(link = true) {
    await goto("/journal/" + articleSlug);
    assert.equal(
        await evaluate(
            "document.querySelector('[data-public-article-byline] bdi').textContent",
        ),
        byline,
    );
    assert.equal(
        await evaluate(
            "document.querySelector('[data-public-author-link]')?.getAttribute('href')||null",
        ),
        link ? "/authors/" + authorSlug : null,
    );
    assert.equal(
        await evaluate(
            `document.body.innerText.includes(${JSON.stringify(privateByline)})`,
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
try {
    lease();
    const initial = state(),
        replay = complete(initial);
    await login("admin");
    if (!replay) {
        if (!page(authorSlug)) await create("author", authorSlug, authorName);
        if (!page(articleSlug))
            await create("article", articleSlug, "مقاله مرتبط صرفاً آزمایشی۹۳");
        if (!page(authorSlug).publications.length) {
            const before = state();
            await editor(articleSlug);
            await click("[data-content-publish]");
            await until("!!document.querySelector('[role=alert]')");
            assert.deepEqual(state(), before);
            assert(await evaluate("!!document.querySelector('[role=alert]')"));
            await goto("/authors");
            assert.equal(
                await evaluate(
                    "document.querySelectorAll('[data-public-author-card]').length",
                ),
                0,
            );
            assert.equal(await status("/authors/" + authorSlug), 404);
            await publish(authorSlug);
            assert.equal(page(authorSlug).publications.length, 1);
        }
        if (!page(articleSlug).publications.length) await publish(articleSlug);
        if (page(articleSlug).publications.length === 1) {
            const first = page(articleSlug).publications[0];
            await publicArticle();
            await editor();
            const invalidBefore = state();
            await fill("[name=content_author_slug]", "../outside");
            await evaluate(
                "document.querySelector('[data-content-draft]').noValidate=true",
            );
            await submit("[data-content-draft]");
            await networkIdle();
            assert.deepEqual(state(), invalidBefore);
            assert(
                await evaluate(
                    "!!document.querySelector('[data-content-draft] [role=alert]')",
                ),
            );
            await editor();
            await fill("[name=content_author_slug]", "");
            await save();
            await publicArticle();
            await publish(articleSlug);
            assert.equal(page(articleSlug).publications.length, 2);
            assert.deepEqual(page(articleSlug).publications[0], first);
            assert(
                !Object.hasOwn(
                    page(articleSlug).publications[1].definition,
                    "author_slug",
                ),
            );
        }
        if (page(articleSlug).publications.length === 2) {
            const old = page(articleSlug).publications;
            await publicArticle(false);
            await editor();
            const preview = state();
            await fill("[name=content_author_slug]", authorSlug);
            assert(
                (
                    await evaluate(
                        "document.querySelector('[data-content-author-preview] bdi').textContent",
                    )
                ).includes(authorSlug),
            );
            assert.deepEqual(state(), preview);
            await save();
            await publish(articleSlug);
            assert.equal(page(articleSlug).publications.length, 3);
            assert.deepEqual(page(articleSlug).publications.slice(0, 2), old);
        }
        if (!page(articleSlug).schedules.length) {
            await editor();
            await fill("[name=title]", "عنوان خصوصی برنامه نویسنده۹۳");
            await save();
            await schedule();
            assert.equal(page(articleSlug).schedules[0].status, "pending");
        }
        if (page(articleSlug).draft.byline !== privateByline) {
            const scheduled = page(articleSlug).schedules[0].definition;
            await editor();
            await fill("[name=content_byline]", privateByline);
            await fill("[name=content_author_slug]", "");
            await save();
            assert.equal(page(articleSlug).schedules[0].status, "cancelled");
            assert.deepEqual(
                page(articleSlug).schedules[0].definition,
                scheduled,
            );
        }
        if (page(authorSlug).draft.title !== privateName) {
            await editor(authorSlug);
            await fill("[name=title]", privateName);
            await fill("[name=body]", "زندگی‌نامه خصوصی پایانی۹۳");
            await save(authorSlug);
        }
        const publications = page(articleSlug).publications;
        await editor(authorSlug);
        await click("[data-content-visibility]");
        await editor(authorSlug);
        assert.equal(page(authorSlug).available, false);
        await publicArticle(false);
        assert.equal(await status("/authors/" + authorSlug), 404);
        await goto("/authors");
        assert.equal(
            await evaluate(
                "document.querySelectorAll('[data-public-author-card]').length",
            ),
            0,
        );
        await editor(authorSlug);
        await click("[data-content-visibility]");
        await editor(authorSlug);
        assert.equal(page(authorSlug).available, true);
        assert.deepEqual(page(articleSlug).publications, publications);
    }
    const frozen = state();
    assert(complete(frozen));
    assert.deepEqual(frozen.financial_rows, [0, 0]);
    await publicArticle();
    await responsive();
    await screenshot("/tmp/kardorost-authors93-article-mobile.png");
    await goto("/authors");
    assert.equal(
        await evaluate(
            "document.querySelector('[data-public-author-card] h2').textContent",
        ),
        authorName,
    );
    assert.equal(await evaluate("window.authorXss||0"), 0);
    assert.equal(
        await evaluate(
            "!!document.querySelector('[data-public-author-card] img')",
        ),
        false,
    );
    await responsive();
    await screenshot("/tmp/kardorost-authors93-catalogue-mobile.png");
    await fill("[name=q]", "%_");
    await submit("form.public-filter");
    await networkIdle();
    assert.equal(
        await evaluate(
            "document.querySelectorAll('[data-public-author-card]').length",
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
        "/authors",
    );
    await goto("/authors/" + authorSlug);
    assert.equal(
        await evaluate("document.querySelector('h1').textContent"),
        authorName,
    );
    assert.equal(await evaluate("window.authorXss||0"), 0);
    assert.equal(
        await evaluate(
            `document.body.innerText.includes(${JSON.stringify(privateName)})||document.body.innerText.includes('زندگی‌نامه خصوصی پایانی۹۳')||document.body.innerText.includes('بررسی کاتالوگ صرفاً آزمایشی')`,
        ),
        false,
    );
    assert(
        await evaluate(
            "!!document.querySelector('a[href=\"/journal/software-authored93\"]')",
        ),
    );
    await responsive();
    await screenshot("/tmp/kardorost-authors93-profile-mobile.png");
    for (const role of ["student", "coach", "organization"]) {
        await login(role);
        assert.equal(
            await status("/admin/content/" + page(authorSlug).id),
            403,
        );
        lease();
        assert.equal(
            await evaluate(
                "fetch('/admin/content',{method:'POST',headers:{Accept:'application/json','Content-Type':'application/json'},body:JSON.stringify({kind:'author',slug:'unauthorized93',definition:{title:'غيرمجاز',excerpt:'غيرمجاز',body:'غيرمجاز'}})}).then(async r=>{await r.text();return r.status})",
            ),
            403,
        );
        await goto("/authors");
        await responsive();
    }
    await login("admin");
    await editor();
    assert.equal(
        await evaluate("document.querySelector('[name=content_byline]').value"),
        privateByline,
    );
    assert.equal(
        await evaluate(
            "document.querySelector('[name=content_author_slug]').value",
        ),
        "",
    );
    await responsive();
    await screenshot("/tmp/kardorost-authors93-editor-mobile.png");
    await editor(authorSlug);
    assert.equal(
        await evaluate("document.querySelector('[name=title]').value"),
        privateName,
    );
    assert.equal(
        await evaluate(
            "!!document.querySelector('[data-content-author-editor]')",
        ),
        false,
    );
    assert.deepEqual(state(), frozen);
    assert.deepEqual(exceptions, []);
    assert.deepEqual(externalRequests, []);
    console.log(
        JSON.stringify({
            result: "passed",
            completed_replay: replay,
            author_publications: 1,
            article_publications: 3,
            cancelled_schedule: 1,
            explicit_names_only: true,
            private_drafts_not_public: true,
            hide_restore_plain_credit_fallback: !replay,
            three_roles403: true,
            widths: [320, 390, 768, 1440],
            external_requests: 0,
        }),
    );
} finally {
    socket.close();
    await fetch("http://127.0.0.1:9222/json/close/" + target.id);
}
