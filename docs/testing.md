# Testing

Three suites that deliberately don't overlap. None catches everything; together they cover
the parts the others structurally can't.

```bash
composer test
```

runs both — unit tests first, then the verify script. Or separately:

```bash
composer unit      # vendor/bin/phpunit
composer verify    # bash test/basic_test.sh
bash test/conformance.sh [BASE]   # the verify script's HTTP half, against any server
bash test/cserve.sh               # the same against c-serve's host and the native app alone
bash test/cserve/diff.sh          # PHP against the native app (app/), answer for answer
composer coverage  # both suites, merged into one report
composer lint      # phpcs + php-cs-fixer, read-only
npm test           # node --test, the elements and the enum mirrors
npm run coverage   # node --test with coverage, held at 100%
npm run check      # tsc over assets/ts/, tools/*.mjs and test/js/*.mjs
```

How the count moved, and what each checker found on its first run, is in
[history/coverage.md](history/coverage.md).

## The split

| | `test/unit/` (PHPUnit) | `test/js/` (node --test) | `test/basic_test.sh` (verify) |
|---|---|---|---|
| **Runs against** | Composer's autoloader | the compiled JS in `public/assets/js/`, in a jsdom DOM | the real `autoload.php`, over real HTTP |
| **Good at** | branches, edge cases, escaping, error paths — and every answer, in-process | what the elements build, and the enum mirrors | integration, what reaches the wire, the deployed shape |
| **Blind to** | what the server does around an answer: `header()` is a no-op under CLI | real layout, real CSS, real network | anything with no observable output |

`test/js/` runs the *built* files rather than the TypeScript, so a build that never ran is a failing
test rather than a passing one, as well as a failure in the drift check. It loads them through
`main.js`, the same entry point the browser uses, so the elements under test are registered the same
way and by the same list. Two of its cases reach back into PHP through `php -r` — the enum parity
ones, and the Permissions-Policy check — because the fact they guard spans both sides. `node --test`
is built in and `jsdom` supplies the DOM; both are dev-only.

**The verify script's HTTP half is also a suite of its own, `test/conformance.sh`.** It holds every
check that is a request and what came back: the routes and their odd targets, the dot segments, the
rendered output, the security headers, caching, language negotiation and the read-only method gate.
Nothing in it loads PHP or reads the repo, so it is the definition of the site that outlives the
runtime ([research/c-serve.md](research/c-serve.md)). Given no `BASE`, it starts `php -S` with the dev
router; given one, it asks that server, with `CONFORMANCE_CURL` for extra curl flags such as
`--cacert`. The verify script sources it and calls `conformance_checks` against its own server, so
`composer verify` still runs every check once and counts them in one total. The helpers both use are
`test/lib/http.sh`. What stays in the verify script is what knows it is PHP: the environment, the
autoloader, the data files, repo hygiene, the demos (their fixture is a `data/demos.json`), the admin,
and the served custom tags, read against `Tag::cases()`.

`test/cserve.sh` runs it against c-serve's host (`./c-serve`, else `~/Projects/c-serve`, or
`CSERVE_DIR`) with the native app (`app/`) and nothing behind it: the files served natively, every
route the app's, and what no route fits the app's own 404 or 405. It runs twice: on `cserve`, the
app `dlopen()`ed, and on `cserve-static`, the production host, the app linked in. The webroot for
both is `public/`, since the committed `app/gen/` is printed against the debug manifest. When
`npm run build:prod` has made `build/dist/`, a third run serves what the box ships. That is
`cserve-static` built from `build/dist/app/`, whose `gen/` `php tools/app-data.php --prod` prints
against the prod manifest (another stamp, no preloads). It builds in a c-serve build directory of
its own and serves `build/dist/public/`. Without `build/dist/`, the third run is skipped with a NOTE.

`test/cserve/diff.sh` is the gate a route passes to go native. It runs two hosts on one staged
tree and compares 370 requests:
- `cserve-front`, the threaded CGI host kept for this, hands everything to php-cgi (the site as
  Strato runs it);
- `cserve` runs the app alone, with `--no-tarpit`, since PHP slows no wrong password down.

It compares:
status, every header in order, and the body byte for byte. The requests cover:
- every page, in each language, as a document and as the SPA's fragment, and its 304;
- the downloads and the language switch;
- a staged demo's gate, page and audio, in ranges;
- every write method, on a route and on an address no route has.

The addresses only PHP has — `/admin` and below, `/drop`, `/api` — are asked of the app alone, and
each must answer exactly as its `/nope` does, the path in the 404 page's terminal aside.

Last comes the app's own tarpit, on a third host with it on, in four checks:
- a wrong password's 401 is held back about a second;
- a guess sent alongside it gets a 429 with `Retry-After`;
- no credentials at all is the plain challenge;
- the right password gets in once the wait is over.

That is 374 cases in all. The race is timed by one PBKDF2, measured first, so it holds under
`SAN=1` too.

It normalises only what is the host's own (`Date`, `Server`, `Connection`, the framing), the
ETag's value, and php-cgi's default `text/html` on a redirect. It first asserts that the app
answers the pages, so an app that never loaded fails at once. It needs `php-cgi` for the PHP side,
which nothing else here does. `SAN=1` runs it under
ASan+UBSan and fails on a sanitizer's report.

`app/gen/` is printed from the PHP and the JSON data files by `php tools/app-data.php` (`npm run
build` runs it). The verify script fails it drifting, and `AppDataTest` reads it as the compiler
will.

`fuzz/site.c` is a libFuzzer target: a request's raw bytes through c-serve's parser to the native app's
routes, under ASan and UBSan. An answer is never a 500, and nothing sent splits or makes a header line.
`make FUZZ=1 build/O2-fuzz/bin/fuzz-site` builds it; the `Makefile` at the root is there for that alone,
and for box's `lab/lab fuzz`. The password's PBKDF2 is stubbed out of it.

`test/cserve/goldens.php` prints what c-serve's toolkit is tested against: Phpanta's own answers
for escaping, the origin check, Accept-Language, If-None-Match, Range, the query and the `lang`
cookie, and the bytes a set of trees renders to. Its output is c-serve's `tests/data/goldens.h`
(`php test/cserve/goldens.php > ~/Projects/c-serve/tests/data/goldens.h`), regenerated whenever
Phpanta's rendering or reading changes, never edited. The trees are built twice, here and under the
same names in c-serve's `tests/markup_test.c`; what they render to is written once.

Vary is asserted as a set (`check_vary`), not as a string. Apache joins it without spaces and
appends what it varies on itself: mod_deflate adds `Accept-Encoding`, and Strato adds
`X-Forwarded-For`.

The division matters in a few concrete places:

- **Nothing ends the request but `App::run()`, so every answer is a value.** `Auth::adminGate()`
  and `DemoGate::enter()` return their `401` rather than exiting, and
  `App::handle()` answers a whole request — gate, router, controller, security headers — without
  sending it. `TestRequest`, from `phpanta/test/`, builds a request without touching `$_SERVER` and
  asks for that answer. So the framework's `ApiTest` asserts that a stranger below `/admin` is sent
  to the entrance, `SecurityTest` that every answer — the `401`, the `303` and the `405` included — leads with the
  security headers, and `ResponseTest` that `/language/de` is a `303` with its cookie, all in-process.
  The verify script asserts the same over real HTTP, because only a real server shows what `header()`
  actually put on the wire.
- **The demo gate keeps the decision beside the refusal.** `DemoGate::admits()` is the bool, asked
  about a wrong password directly; `DemoGate::enter()` is the challenge around it. `DemoTest` asserts
  in-process that an **unknown slug is refused identically to a known one** — the same `401`, each
  in its own slug's realm, nothing else on the wire to tell them apart — and reads the `206`, the
  `416` and the missing `ETag` off the answers. The verify script still curls each of them, for the
  real stack in front.
- **`data/releases.json` is exactly what `ReleaseCodec` writes.** The verify script decodes it and
  encodes it again, and fails on any byte of difference, so a hand edit that drifts from the
  codec's format fails before a tool's next write would have reformatted it silently.
- **`data/demos.json` is gitignored, so no test may assume one exists.** `DemoTest` writes its own and
  hands it to `DemoRepository` through the optional `File` parameter; the verify script swaps in a
  fixture of its own and restores whatever was there **in the EXIT trap**, so an interrupt cannot
  leave the real file swapped out. Both are the seam `DownloadController`'s optional repository is,
  for a stronger reason: the real file holds hashes whose passwords are by design not recoverable, so
  there would be no way to log in to it.
- **`autoload.php` uses the `|>` pipe operator**, which is a parse error below PHP 8.5. PHPUnit never
  touches that file (it boots from Composer), so the verify script exercises it directly and checks
  every class under `src/` actually resolves through it.
- **Two more 8.5 features are asked for by name**, in the same Environment block and for opposite
  reasons. `ext/uri` is what `Element` and `Request` parse URLs with; it is bundled with 8.5 but a
  host can build without it, and its absence is a fatal on every request. `#[\NoDiscard]` fails the
  other way — an attribute a runtime does not know is *ignored*, so the guarantee that a builder's
  result gets used would be quietly gone with every test still green. A loud check for each beats
  finding out either way in production.
- **The 503 "not uploaded yet" branch** needs a release with a link-less format, which the live
  catalogue doesn't have. The unit test builds a synthetic one and hands it to `DownloadController`
  through its optional `ReleaseRepository` parameter — that argument exists purely as this seam.
- **Escaping** is unit-tested because it needs hostile inputs (`<script>`, `&`, quotes, multibyte)
  that the real catalogue will never contain.
- **The SoundCloud client has never made a request**, and the tests are why that is fine rather than
  a gap. `Http\Transport` is an interface and `Client` takes one, so `SoundCloudTest` answers every
  request from an array and asserts what went out. No credentials are set up yet; when they are, the same
  tests still describe the contract. `ReleaseTrackTest` stops where `ReleaseFolderTest` stops — the
  command's uploading branch needs a folder whose audio `metaflac` and `ffprobe` can read, so what
  is covered there is every path that *refuses*.
- **The front end is compiled**, so PHPUnit never sees `assets/ts/`: `test/js/` covers what the
  elements build, and the verify script runs it, type-checks all three JavaScript trees and asserts
  the committed JS is current. Those three checks are skipped with a printed NOTE when
  `node_modules/` is absent, so `composer test` still runs end to end on a clone that has only ever
  seen `composer install`. The `style.css` drift check needs only `node`, so it runs on a bare clone
  rather than skipping.
- **The embed's markup is built client-side**, so its assertions are split by where the markup is
  made. `EmbedTest` holds the contract the server has — the element and its attributes;
  `test/js/soundcloud-player.test.mjs` holds the widget URL, the attribution and the
  SoundCloud-hosts-only rule. `test/js/soundcloud-profile.test.mjs` is the same split for the home
  page's profile player, and asserts only what differs: the resource the widget resolves, and the
  attribution crediting the artist once with no dangling separator after it. Everything the two
  share is `SoundCloudWidget`'s and is pinned in the player's file, not twice.

### The framework's checks, run here

`phpanta/` has a suite of its own, which runs under a test app rather than this site (see
[phpanta/docs/testing.md](../phpanta/docs/testing.md)), and `composer unit` runs it after this one.
It holds the framework to its own rules — its `BoundaryTest`, `GuidelineTest` and `NoDiscardTest`
read `phpanta/` alone. The same three run here over `src/`, through `SourceTree` pointed at this
tree, and two checks stay here because only the site can make them:

| Check | What it holds |
|---|---|
| `BoundaryTest` | no `NeuroSYS\` class is named anywhere under `phpanta/` — the framework's own boundary test already fails on one, and this is the site saying so in its own words |
| the verify script | nothing under `phpanta/` mentions the site's namespace, comments and docs included; every link in its documents stays inside it; every framework class loads; no markup from a string, no outbound request, one `openssl_` caller |
| `GuidelineTest` | the five habits, over `src/`, with the site's excuses pinned |
| `NoDiscardTest` | every result under `src/` that must not be dropped |
| `TranslationTest` | every translated enum is reachable from `Texts`, and written in every language |

The front end's tests stay in `test/js/`. They load the compiled tree, and the framework's eleven
modules are part of it.

## Adding a unit test

Drop a `*Test.php` into `test/unit/`, namespace `NeuroSYS\Test\Unit`. `NEUROSYS_ROOT` is defined by
`test/bootstrap.php` if you need the real data files.

Files are grouped by layer or by feature, not one-per-class. The site's are `ModelTest`,
`ProductionTest`, `WaveformTest`, `EmbedTest`, `HtmlTest`, `ViewTest`, `PageTest`, `ServiceTest`,
`ResponseTest`, `RoutingTest`, `AppTest`, `SecurityTest`, `DemoTest`, `HealthTest`,
`LanguagesTest`, `TranslationTest`, `BoundaryTest`, `NoDiscardTest` and `GuidelineTest`. `SourceTree`
is a helper rather than a suite, and so are the framework's fixtures (`UpdateFixture`, `TextFixture`,
`PhpInputStream`), which `test/bootstrap.php` loads from `phpanta/test/`. The tooling's tests are
listed under [The development tooling](#the-development-tooling).

A test that names no class of this site belongs to the framework, and lives in `phpanta/test/unit/`
— collections and files, the request and every answer, every header value, the router, the markup
tree, auth, the API and its gate, health, the CLI layer. The files here that share a name with one
there keep only what is this site's own: `AppTest` its paths and facts, `DemoTest` its demos, `ResponseTest` its controllers, `SecurityTest`
its routes behind the gate and the hosts its policy names, `RoutingTest` its route table, `HtmlTest`
its tags, stylesheet and privacy page. See [phpanta/docs/testing.md](../phpanta/docs/testing.md).

Several are named for something other than a layer, because that is what they are about: `PageTest`
covers the pages that are only content — the home hero, the imprint, the privacy policy — and
`NoDiscardTest` and `GuidelineTest` are
named for facts that span every namespace at once and belong to none of them. Those last two read
the codebase rather than running it.

**A new class needs its `#[CoversClass]` line**, and so does a class a test exercises that is not
its subject — see [A number is not a measurement](#a-number-is-not-a-measurement).

## Adding a front-end test

Drop a `*.test.mjs` into `test/js/` and import `./dom.mjs` first — it builds the JSDOM, installs the
globals and loads the real `main.js`, so every element is registered by the same list the browser
uses. Import a module directly only for what `main.js` does not expose: `Navigation`, and the
mirrored enums.

`dom.mjs`'s document is `<main id="content">`, which is not decoration. Without it
`Navigation.forDocument()` returns null and `main.js`'s `?.start()` wires nothing, so a DOM missing
it silently tests the SPA switched off — the one state no real page is ever in. It also installs
`Element`, `HTMLAnchorElement`, `history` and `location`, which Node does not define and Navigation
needs the moment a link is clicked.

It also carries a **recording 2D context** and a `ResizeObserver`, because jsdom implements neither
and the real `canvas` package is a native build against cairo. Recording is the better test rather
than merely the cheaper one — what is worth asserting about a waveform is which bar was drawn where,
in which colour, at which opacity, and a real canvas would answer that only by being read back as an
image.

The suites are `soundcloud-player`, `soundcloud-profile`, `terminal-window`, `cover-art`,
`demo-waveform`, `nesting`, `navigation`, `navigation-start`, `passkey`, `vocabulary` and
`enum-parity`. `passkey` stubs `navigator.credentials` and relies on the `Passkey.start()` that
`main.js` already made when `dom.mjs` loaded it, which is the start a real page gets.

**Both test commands name their files.** `node --test` with no argument matches
`**/test/**/*.?(c|m)js` among its default patterns, which is everything under `test/` — `dom.mjs`
included, which would run as a suite with no tests in it. `npm test` and `npm run coverage` pass
`'test/js/*.test.mjs'`, quoted so node expands it rather than the shell, and the verify script's two
invocations pass the same glob. (history: [history/coverage.md](history/coverage.md))

## Fixtures on disk

Several suites need real files: a credentials file for the gates, a data file for a repository, a
folder that reads as a release. They all build them the same way —
`Directory::temporary('neurosys-admin-')` in `setUp()`, `->file('x.php')->write(…)` for each fixture,
`->remove()` in `tearDown()`.

The directory is random per call, so two suites running at once cannot collide, and prefixed, so
anything left behind by a test that died says which suite left it. `remove()` refuses to recurse: a
fixture is one level deep, and a recursive delete is not something to have lying around where
somebody could reach for it with a path they had not checked.

## Invariants worth keeping green

A few tests exist to stop a specific mistake coming back, not to cover a line:

- **Nothing loads from a third-party host on page load.** `ViewTest` asserts every `src` and every
  stylesheet `href` in the layout is same-origin, and that no `<iframe>` reaches a release page before
  the consent gate is clicked. Breaking either makes us a joint controller for the transfer
  (CJEU C-40/17) — see [branding.md](branding.md).
- **A collection inside a `readonly` object cannot be appended to.** `readonly` protects the
  reference, not what it points at, so `Collection::with()` returning a copy is what actually makes
  `Release::$formats`, `Terminal::$fields` and `SoundCloudEmbed::$options` immutable. `SupportTest`
  builds a `Release`, calls `with()` on its formats and asserts the release still has one.
- **A copy-returning builder's result cannot be dropped.** The half of that guarantee the compiler
  can hold: `with()`, `allow()`, `attr()` and `containing()` carry `#[\NoDiscard]`, `failOnWarning`
  turns the resulting `E_WARNING` into a failing test, and `NoDiscardTest` pins which methods carry
  it in both directions — plus `Auth::accepts()`, the one that is not a builder and the one where a
  dropped result is a gate that never ran. The deliberate discards are the tests that prove a
  builder did *not* mutate its receiver, and each is spelled `(void)`.
- **A bare array, a bare string and a bare `array_*` call need an argument, not a habit.**
  `GuidelineTest` reads `src/`
  with reflection and the tokenizer and refuses two shapes: an `array` in a declared type, and a
  string literal that a vocabulary already spells — either because an enum the file names has a case
  for it, or because another class writes the same word. An exception is `#[BareArray('why')]` or
  `#[BareString('literal', 'why')]`, the reason is mandatory in the attribute's own constructor, and
  the two sets are pinned in **both** directions: an unexcused violation fails, and so does an excuse
  for something that is no longer one — an attribute left behind after the array became a collection
  is a sentence about code that is not there, and it reads as true because it used to be. A variadic
  is not a bare array and never will be; punctuation is not a name; and an attribute's own arguments
  are prose, not code. See [guidelines.md](../phpanta/docs/guidelines.md) for the four kinds of array and three kinds
  of literal that are on the lists, and for the one entry — a regex in two files — that is a real
  duplication kept on purpose. The third rule is table-driven: only the array functions a collection
  has a member for are asked about, so the table is both the rule and the answer to "which member
  should I have used", and writing a member is what adds a row.
- **The `@` operator does not appear.** Every suppression is `Support\Diagnostics::muted(…)`, which
  installs an error handler for one closure and takes it down in a `finally`. This is the one rule
  with no excuse mechanism and the one that walks `tools/lib/` as well: `@` silences every
  diagnostic in the expression at any severity, including one nobody anticipated, and it cannot
  answer "did *this* call warn" because `error_get_last()` is process-global. `SupportTest` covers
  both members; the rule itself is a tokenizer walk in `GuidelineTest` that names the file and line.
- **Every exception is one of ours, declared, and caught by name.** Four questions in one place:
  a `throw new` names a class in `NeuroSYS\Exception`; a method that throws declares it; a `catch`
  names a concrete class rather than `Throwable` or `Exception`; and a `catch` that binds a variable
  and then throws hands that variable on, or the trace stops at the wrap and the real failure is
  gone. `CollectionException extends TypeError` and `GuidelineException extends
  InvalidArgumentException`, so an `expectException` naming the SPL class still matches — which is
  the point of extending an SPL class rather than replacing it.
- **Nothing reaches a visitor as a PHP fatal.** `public/index.php` installs a
  `set_exception_handler` before anything else can need one: it logs the fault with its class, its
  provenance (`SiteException` or not), its file and its line, then sends a 500 with a body of
  exactly `500` — no message, no class, no trace. Only the verify script can see it, since
  `header()` is a no-op under CLI.
- **Nothing under `src/` slips its type.** Riding along in the same file, all three at zero:
  `declare(strict_types=1)` in every file, a declared type on every parameter, return and property,
  and a backing value on every enum. Cheap to ask, and each is invisible when it goes — a missing
  `strict_types` turns one file's types into suggestions, and a pure enum case is a TypeScript
  parity test with nothing to compare against.
- **An unknown demo is indistinguishable from a wrong password.** A `404` for a slug that names
  nothing and a `401` for one that names something is a catalogue of unreleased tracks, readable one
  guess at a time. The verify script asserts both answer `401`; `DemoTest` asserts the reason it is
  also true of the *timing* — `DemoGate::enter()` verifies against
  `PasswordHash::unmatchable()` before refusing, so the unknown case pays the same bcrypt the known
  one does. A uniform status code undone by a stopwatch is not uniform.
- **No URL segment can name a file.** A demo's audio is addressed by a label the demo declares, never
  by a file name, so a traversal is a label matching nothing and a `404` like any other. Both suites
  check it — `DemoTest` through the controller with encoded dots, the verify script over HTTP — and
  `DemoTrack` refusing a file name with a separator in it is the second guard, for a typo in
  `data/demos.json` rather than for anything a visitor can send.
- **A path-shaped URL really is a path on this site.** The framework's `MarkupTest` walks every spelling of a bare
  authority past `Element` — `//host`, `/\host`, and the two that hide one behind a tab or a
  newline, which no list of prefixes catches. `Element` puts the question to PHP 8.5's WHATWG
  parser, so the answer covers spellings nobody wrote down. (history: [history/markup.md](../phpanta/docs/history/markup.md))
- **Download logging stays off.** `ServiceTest` asserts `Config::DOWNLOAD_LOGGING === false` and that
  the referrer is never read. It's a privacy-policy decision before a code one — see `CLAUDE.md`.
- **A wrong password is refused.** The site has no `data/admin.php` — no route stands behind the
  Basic admin gate — so the framework's `AuthTest` is what compares a credential: it supplies a
  real bcrypt hash (cost 4, so the suite stays fast) and walks a dozen near-misses past it: wrong
  case, a prefix of the right password, the right password with a character appended.
- **An unconfigured gate is closed, not open.** An empty `pass_hash` accepts nobody, including
  somebody sending an empty password. `password_verify()` against an empty hash is false anyway, so
  the explicit guard is documentation rather than behaviour — and the test asserts the behaviour, so
  it holds whichever of the two is doing the work.
- **A truncated log line costs that line and nothing else.** The downloads log is append-only and a
  crash can cut it mid-write, so `DownloadLogEntry::fromJson()` answers null for a line it cannot
  read rather than throwing, and `ServiceTest` has the truncated row.
- **A falsy setting is still an answer.** `max_execution_time` is `'0'` on a runtime with no limit,
  and `'0'` is falsy, so `?:` would print the most interesting answer that directive has as "nothing
  to say". `HealthFact` asks `=== ''`, and `SecondsFloor` is told which value means no limit
  rather than reading `0` as below every floor. `RequirementTest` has the rows for both.
- **A value PHP reads leniently is not met.** `ini_parse_quantity()` reads an unparseable size as
  `0` "for backwards compatibility", and for `post_max_size` that means unlimited. `ByteFloor`
  watches for the diagnostic and fails the value, and `RequirementTest` has the row.
- **The floors agree with their other statements.** The extension list and the PHP floor are also
  written in `composer.json`, and the two size floors derive from `ApiGate::MAX_BODY`. `HealthTest`
  holds `PhpExtension`'s cases and the PHP floor to `composer.json`'s `require`. Composer never runs
  on the server, so without that check a drift would surface only as a host passing a check it
  should fail.
- **The imprint states one address, four times.** It is a legal document, and one built from four
  copies of an address is one with a wrong address eventually. `PageTest` asserts the four rendered
  blocks are byte-identical, not merely present.
- **Every asset path resolves to a file, and every third-party origin is one the CSP accepts.**
  A mistyped `Site::STYLESHEET` is a 404 that renders an unstyled page with nothing in a log; an
  origin carrying a path is a CSP directive the browser drops while the URLs built from it stay
  valid. `AppTest` walks both sets — the asset paths against `public/`, the origins through
  `CspHost`, which is the same class the policy validates them with.
- **Download cards carry `data-no-spa`.** Without it `Navigation` fetches the 303 and swallows it, and
  downloads silently stop working while every page still looks fine.
- **The set of custom elements is closed.** An element the browser has never heard of renders as an
  inert inline box with no error, so a misspelled tag is invisible. `ViewTest` pins the tag set the
  views emit; the verify script checks the other direction, that everything `assets/ts/elements/`
  registers appears in the served markup. The two together catch a rename on either side.
- **The consent gate reserves the player's height.** `Embed::height()` feeds `--player-height`, so the
  placeholder and the real iframe are the same size and the page doesn't jump.
- **No view emits an inline style or event handler, and `style-src` has no `'unsafe-inline'`.**
  SoundCloud's attribution block is styled through the CSSOM, so nothing needs the allowance. Two
  assertions keep it away — one on the policy, one on the views.
  (history: [history/security.md](history/security.md))
- **Every custom tag served is registered.** Checked in that direction, not the reverse: the
  terminal's own tags are registered but built by `<terminal-window>`, so no view emits one and
  asking for them in the markup would fail for the wrong reason.
- **Every tag the sources register is one `main.ts` imports.** The other half of the same invariant,
  and the half the verify script structurally cannot see: registration is a side effect of importing
  the module, and a tag an element builds itself — `<terminal-cursor>` — never appears in a response.
  `vocabulary.test.mjs` reads the tags out of `assets/ts/elements/` and asserts each one is
  registered once the real `main.js` has loaded. It also pins the file layout: one
  `customElements.define` per module, and a module named for the class it exports.
- **A tag outside the element it belongs inside says so — every one of them.** `NestedElement` is
  what the otherwise behaviourless classes do, so `nesting.test.mjs` checks it for all twelve. The
  pairings are not restated there: each tag is asked where it belongs by being put somewhere it is
  not, and the answer is read off the error message, so adding a nested element covers it
  automatically. It also asserts the guard looks through the card anchors rather than only at the
  direct parent, and that the message names tags rather than class names on both sides.
- **A download link is left to the browser.** The `data-no-spa` half of the same invariant
  `ViewTest` asserts about the markup: without it `Navigation` fetches the download route, gets the
  303 and swallows it, and downloads stop working while every page still looks right.
- **A SPA fetch asks for a fragment.** `X-Requested-With` is the entire signal, and drift on either
  side means the server answers with a whole document that `Navigation` then writes into `<main>`.
  `navigation.test.mjs` reads the header off the real fetch; the parity test keeps the two names
  equal.
- **A navigation that fails is handed back to the browser.** `pushState` has already run by the time
  a response arrives, so a 404 or a dead connection would otherwise strand the visitor on a URL
  they never got. Every fallback is `location.replace`, and so is a response that is not
  `text/html`; `assign()` would leave the failed entry behind for back to land on, and
  `navigation.test.mjs` fails any call to it.
- **Back and forward return to where a page was left.** Scroll restoration is `Navigation`'s
  (`scrollRestoration = 'manual'`), so a lost position is a visitor thrown to the top of a long list
  with nothing reporting it. `navigation.test.mjs` walks jsdom's own session history back and forth
  and reads the positions off `scrollTo`; `navigation-start.test.mjs` covers the entry a reload
  lands on.
- **A swap moves focus and says so.** Focus goes to `#content`, and the new title into a polite live
  region that is out of sight but not `hidden`, which would hide it from the screen reader it is for.
- **The SPA switches itself off rather than throwing.** No `#content` means `forDocument()` returns
  null, nothing is registered, and every link stays the plain href it always was.
- **The cover falls back without an inline handler.** `onerror=` would need `'unsafe-inline'` in
  `script-src`, which is the one allowance the policy is careful not to carry. The listener is
  attached before `src` is assigned, so a response that fails immediately cannot beat it, and
  `once: true` means a placeholder that is itself missing fails quietly instead of looping.
- **No markup is built from a string.** Every page is a tree of `View\Html` nodes, and the verify
  script fails on a heredoc or a `'<tag'` literal anywhere under `src/` outside `Element` and
  `Doctype` — the two files whose job is turning a tree into text. Proved by putting `<b>` in a
  view's text and watching it fail.
- **Markup this codebase did not write is parsed in exactly one place.** `Element::containingHtml()`
  is the one door a document from outside PHP comes through, and the standing rule that nothing a
  request can influence goes near it is only worth having if the next caller has to be argued for.
  `HtmlTest` scans `src/` and asserts both halves: `['PrivacyView.php']` calls `containingHtml(`, and
  `['Element.php']` calls `MarkupParser::parse(`. (history: [history/markup.md](../phpanta/docs/history/markup.md))
- **The real privacy policy parses.** Not a fixture — `HtmlTest` reads `data/privacy.de.html` and
  `data/privacy.en.html` themselves, so an e-recht24 re-export that brings an element or an attribute
  the enums do not have fails here rather than reaching a page. It also asserts the document says the
  same thing afterwards: the bytes deliberately differ, because `&auml;` comes back as `ä`, so what
  is compared is the text content with whitespace collapsed.
- **Every vocabulary enum spells its name as its backing value.** `MarkupParser` resolves a name with
  `tryFrom()` where the honest question is "which case has this `tagName()`" — a native lookup rather
  than a scan over seventy cases per element. The two are the same question only for as long as this
  holds, so it is pinned rather than assumed, along with the parser's two registries in both
  directions against reflection over `src/`.
- **Nothing under `src/` makes an outbound request.** `index.php` answers requests and never issues
  one, which is what lets the privacy policy claim no server-side call reaches a third party. The
  verify script greps `src/` for `curl_*`, `fsockopen` and `stream_socket_client`. Proved by
  dropping an `fsockopen` into `src/` and watching it fail.
- **curl is called in one place, `phpanta/tools/lib/Http/CurlTransport.php`.** The SoundCloud upload
  and the signed admin calls are the only outbound requests this repo makes, and that class is the
  only one that makes them — the verify script greps both `tools/lib/` trees for `curl_` — the same
  arrangement `Release\Probe` has for shelling out. Options set once cannot disagree between call
  sites, and two of them matter: certificates are verified, and redirects are not followed with a
  credential and a 50 MB body attached.
- **Every multipart field an upload sends is a `TrackField` case.** An API drops a field it does not
  recognise rather than refusing the request over one, so `track[titel]` uploads the file, answers
  201 and leaves an untitled track. `SoundCloudTest` asserts the whole field map, keys included,
  against what `TrackUpload` builds — and the OAuth parameter names beside it stay literals on
  purpose, because misspelling one of those is refused in words before anything is sent.
- **A rotated refresh token reaches disk before the next request goes out.** SoundCloud's refresh
  tokens are single-use: the response carrying the next one has already voided the one that was
  spent, so losing it costs a browser round trip to recover from. The test asserts the *order* — the
  store holds the new token, and the upload that follows carries the new access token.
- **A void element refuses children.** `<img>text</img>` is not markup a browser fixes, it is markup
  it reinterprets, so `Element::containing()` throws rather than emitting it.
- **No attribute value reaches the markup unescaped.** `Element` escapes once, in one place, rather
  than a `htmlspecialchars()` call per attribute at every call site — forgetting one of those is an
  injection. `ViewTest` asserts a value carrying `" onload="` comes back fully escaped, and that a
  boolean attribute and an empty value stay distinguishable (`narrow` vs `options=""`).
- **The tag and attribute names match their PHP originals.**  The same parity test as the value
  enums, but they fail differently: a wrong value usually shows, a wrong name shows as nothing —
  `getAttribute` returns null, or the browser lays out an inert inline box. `tone` and `loaded` are
  the two with no PHP side, read only by the stylesheet, and no test can follow them.
- **The origins the client uses are the origins the CSP allows.** `Site::PLAYER_HOST` is both the
  widget URL `SoundCloudPlayer.ts` builds and the whole of the CSP's `frame-src`; the parity test
  compares the two sides. A drift would show up only as a blocked frame in the console.
- **Every class name is styled, and every styled class is named.** `HtmlTest` parses `style.css`
  with comments stripped and compares its class selectors against `CssClass::cases()`. Both
  directions fail, and differently: a case the stylesheet never mentions is an element styled by
  nothing, and a selector no case names is dead CSS. This is the only mirror in the codebase whose
  actual reader can be tested.
- **Every tag is styled, and every styled tag is a `Tag` case.** The same check for the custom
  elements: without it a tag name in the stylesheet is a bare string with nothing on the other end,
  so renaming a case leaves the CSS quietly not matching. Unlike a misspelled tag in markup — which
  at least renders visibly wrong — an unstyled element on a dark page reads as a layout bug rather
  than a typo, and reaches no console.
- **Every tag is styled by exactly one part.** `assets/css/elements/` mirrors `assets/ts/elements/`
  at the component level, so "where is `<terminal-key>` styled?" has one mechanical answer. Two parts
  naming a tag is the failure worth naming: whichever `main.css` imports later wins, silently, and
  the loser reads as a rule that simply does not apply. A part named for a component may only style
  tags whose modules live in it, so a rule cannot wander into the wrong file.
- **`card.css` is the one part named for a concept.** The same idiom as the parse pin above: the
  catalogue entry and the download entry genuinely share a look across two component directories, so
  the exception is pinned rather than trusted, and a second one has to be argued for by editing the
  assertion. Proved by adding a stray part and watching it fail.
- **The committed stylesheet is current with `assets/css/`.** The CSS half of the JS drift check
  below, and for the same reason — `deploy.sh` builds what it ships out of `public/`, so a part
  edited without a rebuild would ship a stale stylesheet nothing else notices. `phpanta/tools/build-css.mjs`
  has no dependencies, so unlike the TypeScript checks this one runs on a clone that has never seen
  `npm install`. The build itself refuses a part imported twice, an import that does not resolve, an
  absolute import, and a rule sitting in a manifest.
- **The asset manifest is current with the built assets.** `src/NeuroSYS/AssetManifest.php` is walked
  out of the compiled JS and read by `Layout` for the stylesheet href, the script src and the whole
  `<link rel="modulepreload">` list. Stale, it is the quiet kind of wrong — it names a build stamp
  that is no longer what sits at those URLs, so a visitor is handed a year-immutable copy of the
  wrong thing, or every hint misses and each module is fetched twice. Like the stylesheet check this
  reads only committed files, so it runs on a clone that has never seen `npm install`.
- **Every preloaded module resolves.** The drift check proves the manifest matches the graph; it
  cannot prove it points at anything, because the href is a graph path under a URL base written by
  hand in `phpanta/tools/build-assets.mjs`. So the verify script asks the dev server for every one of
  `AssetManifest::MODULES` (49 in the debug tree), and `ViewTest` asks the filesystem the same
  question — which fails in the fast suite, without a server. A preload that 404s is the quietest
  failure here: the module is simply fetched late, the slow way, and the console offers at most an
  unused-preload notice.
- **The entry point is not also preloaded.** `main.js` is the `<script src>` already in flight, so
  hinting it too is a second instruction to fetch a file the browser is on its way to fetching.
  Asserted in both suites, on the generated list and on the served page.
- **Every asset URL carries the build stamp, and they all carry the same one.** The stamp is what
  makes a year of `immutable` safe; an unversioned URL in that list would be cached for a year under
  a name that can later mean something else. Two stamps at once would mean two versions of one graph
  being served — and since a relative specifier inherits the segment it was loaded from, the modules
  under the older one would go on importing each other.
- **`.htaccess` and the dev router strip the same version segment.** One rule in two languages, with
  nothing but this check between them: drift, and the dev server 404s a URL that works live. A
  second check asserts *both* `php -S` invocations in the verify script load the router, because
  `composer test` and `composer coverage` each start their own. (history:
  [history/frontend.md](history/frontend.md))
- **The mirrored enums match their PHP originals.** `assets/ts/model/` is a second copy of facts from
  `src/NeuroSYS/Model/`, compared case by case and in declaration order — the order is the order the
  widget query string is built in, so a reorder is a real bug and fails like one.
- **The server emits no SoundCloud address.** `<soundcloud-player>` builds the widget URL, so there is
  nothing in the served page for a browser to preconnect or prefetch before the visitor consents.
  Asserted on `toElement()` in PHP and against `w.soundcloud.com` over HTTP in the verify script.
- **The CSP names no host but SoundCloud.** A CDN sneaking into a future edit fails the test
  rather than shipping — asserted against `ContentSecurityPolicy::hosts()`, so it sees the typed hosts
  rather than grepping the rendered header.
- **The Permissions-Policy denies nothing the player asks for.** It is built with `denyAll()`, so adding a
  case to `PermissionsPolicyFeature` denies that feature everywhere — including inside the SoundCloud
  iframe, which requests `autoplay; encrypted-media`. The test reads the iframe's own `allow` attribute and
  checks the policy against it, so the two can't drift apart silently.
- **The `Allow` header says what the gate does.** It is derived from `HttpMethod::isReadOnly()`
  rather than written out, and `SecurityTest` asserts both halves — that the read-only cases are
  exactly GET and HEAD, and that a refused request's header matches.
- **Every route pattern is plain segments and placeholders.** `Route` quotes a pattern's static parts,
  so a `.` would match only itself; the check keeps the addresses the site names plain, which is a
  decision about URLs rather than a guard for the regex.
- **The committed JS is current with `assets/ts/`.** `deploy.sh` builds what it ships out of
  `public/` in the working tree, so editing a `.ts` and forgetting `npm run build` would deploy the
  previous JS in silence. The check rebuilds into a scratch `outDir` and diffs. That scratch
  directory has to sit exactly three levels below the repo root, like `public/assets/js/` does, or
  every source map's `sources` path differs and the diff fails for a reason that has nothing to do
  with staleness.
- **The prod tree builds, ships no source map, and still passes.** `public/` is the debug tree;
  `build/dist/` is what deploy uploads — bundled, minified, maps deleted, its own manifest. Every
  failure here is invisible in a browser until it is live, so there are six checks: the tree builds;
  it carries no `.map` and no `sourceMappingURL`; its manifest points at the same entry and
  stylesheet as the committed one; it preloads nothing, as a bundled tree should; the entry URL it
  names has bytes behind it; and **the whole client-side suite re-runs against the shipped bytes**.
  The manifests are deliberately not diffed against each other — the debug one lists every preload
  and the prod one none. The re-run is the check worth the most — `test/js/dom.mjs` takes its tree
  from `PHPANTA_JS_DIR`, so the nesting guards, `TerminalWindow`'s subtree, both embeds and
  `Navigation` execute what the server will send. `npm test` and `npm run coverage` use the debug
  tree by default; the 100% gate is measured against `public/assets/js/**`, which is why the debug
  tree stays readable rather than being minified in place.
- **All three JavaScript trees type-check.** `assets/ts/` with the config the build uses —
  `strict`, `noUncheckedIndexedAccess`, `exactOptionalPropertyTypes` — which is the front end's
  equivalent of the typed value objects on the PHP side: a `data-` attribute rename becomes a
  compile error instead of the literal text `undefined` appearing on the page.

  `tools/*.mjs` and `test/js/*.mjs` are checked in place through `tsconfig.tools.json` and
  `tsconfig.test.json`, both `checkJs` and both emitting nothing. The tools are the ones worth
  having: they write the three committed artefacts this script then diffs, so a wrong *output* is
  caught by the diff and a crash on a path the build has never taken is caught only by the checker.
  The tools match `tsconfig.json` exactly, `noUncheckedIndexedAccess` included.

  The tests are checked less strictly, and the two settings that are off are off for a reason
  stated in the config: `strictNullChecks`, because a test asserting on `el.querySelector('canvas')`
  wants that null to throw — the throw *is* the failing assertion, and guarding 83 of them would
  trade loud failures for silent skips — and `noImplicitAny`, because annotating 52 assertion
  callbacks would bury the three shapes worth stating. What is left is drift between a helper and
  its callers: don't give a test helper a destructured parameter with a `= {}` default, because it
  drops every property without a default of its own from the inferred type, and the call sites
  passing it check nothing. (history: [history/coverage.md](history/coverage.md))

## Coverage

Two commands, because they measure two languages:

```bash
composer coverage   # PHP — both suites merged; the figure is below
npm run coverage    # front end — 100% of lines, branches and functions, enforced
```

### The front end

`node --test` has coverage built in. The thresholds in the `coverage` script are set to 100 across
lines, branches and functions, so this is a gate rather than a report: a new branch nothing
exercises fails the command. That is affordable here and nowhere else — `assets/ts/` is fifty-nine
small files with one job each, the framework's eighteen among them. It has teeth the other way too: an unreachable fallback such as
`?? 0` on an index that cannot miss is refused, which is why `DemoWaveform` reads its bytes with a
`charCodeAt` that needs no fallback at all.

It runs with `--test-coverage-include-all`, which is the front end's version of the `#[CoversClass]`
trap below: without it a module nothing imports is not reported as uncovered, it is not reported at
all. Coverage is measured against the compiled output in `public/assets/js/`, the same files the
tests load and the browser runs.

### PHP

```bash
composer coverage
```

Runs both PHP suites, merges what each measured, and writes `build/coverage/` — a text summary, a
clover XML and a browsable HTML report. **99.71% of lines** (5595/5611), derived on 2026-09-14
(with the admin's browser side — passkeys — on top of `1beb374`, with `pdo_sqlite`
loaded — without it the database tests skip and `Data/` reads as untested). This is the one place the figure is written: CLAUDE.md points here rather than
carrying a copy, and when it changes, it is re-derived from the clover output and changed here.

Merging is the point. PHPUnit measures `test/unit/` and nothing else, and however much it asserts
about an answer, the lines that put one on the wire — `App::run()`, `Answer::send()`,
`SecurityHeaders::send()` — only the verify script reaches, because `header()` is a no-op under CLI.
Unmerged, they read as untested when they run on every request.

So the verify script's dev server collects its own. With `PHPANTA_COVERAGE_DIR` set it starts
under `XDEBUG_MODE=coverage` with `phpanta/tools/coverage-prepend.php` as `auto_prepend_file`, which
records line coverage and writes it out **from a shutdown function** — the whole trick, because a
shutdown function runs however the request ends, a fatal included. That is
one dump per request; `tools/merge-coverage.php` unions them with PHPUnit's `--coverage-php` output
and renders the combined report. `composer verify` on its own is untouched and sets nothing.

#### What is deliberately not covered

Sixteen lines, in five groups, and every one of them deliberate — behind a switch that is off on
purpose, behind a credential the repository does not hold, or on a failure no test can arrange:

- **`DownloadLogger::log()`'s body (7 lines)** is behind `Site::DOWNLOAD_LOGGING`, a `false`
  constant that both suites assert stays false. It is dead on purpose. Reaching it would mean making
  the switch injectable, which is exactly the guarantee that assertion exists to make — so the lines
  stay uncovered and the switch stays a constant. The locked append lives in
  `Support\File::append()`, which is tested directly, so what is behind the switch is the switch and
  the entry it does not build.
- **`App::run()`'s catch (3 lines)** runs only when a controller throws on a real request, and no
  route here throws. Everything the catch does is tested directly: `ErrorLog::faultLine()` is the
  line it logs, and `App::fault()` is the answer it sends, both in the framework's `FaultTest`.
- **`File::write()`'s two abandon-the-temp-file branches (4 lines)** fire when a file this process
  just created cannot have its mode set, or cannot be filled. `chmod()` on a file you own fails only
  under conditions a test would have to be root to arrange; `file_put_contents()` on a path `touch()`
  just succeeded at fails on a full or read-only filesystem. Both exist so a half-written file is
  never left behind under the temp name — and the first also so a credential is never left readable.
  The **rename** branch beside them *is* covered, by writing at a name a directory already holds,
  which is also what the update applier's "could not be written" report is asserted through.
- **`FileBody::chunks()`'s short-read break (1 line)** fires when `fread()` returns nothing on a
  handle that is not at EOF — a file truncated between the `size()` that set the `Content-Length` and
  the read that fills it. Same kind of branch as the chmod one above: it exists so a truncated file
  ends the response rather than looping, and there is no way to arrange it from a test. The guard
  beside it *is* covered, by deleting the file between answering and reading the body — and that one
  mattered, because opening an unreadable file warns, and by then the headers have gone out, so the
  warning would print into the audio. The `fopen` is muted for the reason `File::read()`'s is.
- **`ReleaseRecord::take()`'s failed completion (1 line)** fires when the push's record of the
  release it replaces cannot be marked complete — the second write of an index whose first write,
  moments before in the same call, succeeded. Only a disk or quota filling mid-push arranges that.
  It stays because without it a record left marked incomplete would pass for one taken, and the push
  would go ahead with no way back; every other way the record can fail to be taken *is* covered.

#### Keeping the count honest

The sixteen are a property of what is *deliberately* untested, not a budget that grows with the
code. Every pass since the figure was first written has held it there or lowered it, and the way it
did is the rule:

- **A change that adds guard branches covers them in the same commit.** A class made of refusals is
  tested as one data-provider row per refusal — `MarkupParser`'s seventy lines are all covered that
  way.
- **A branch a test cannot reach is deleted, not covered.** An unreachable guard is usually saying
  something about the code rather than the test: `UpdateApplier::check()` returns the `UpdateRoot` so
  nothing asks `UpdateRoot::of()` for a null that cannot happen; `Diagnostics::handles()` is the one
  decision both handlers call, so there is no early return to excuse; a static class carries no
  private constructor for a reflection call to "cover". Dead defensive code is worse than none,
  because a reader cannot tell it apart from live code.
- **A guard for a case that cannot happen is not written.** `PhpSetting::configured()` casts
  `ini_get()`'s `string|false` because every directive it names exists; `CapabilityDeployment`
  shows a data file's presence and whether git tracks it as two columns rather than a verdict with
  an arm no real checkout reaches, and `health` declares only the tracked files as requirements.
- **`?:` on one line where both arms are exercised**, rather than `if` on four — a statement rather
  than a branch under line coverage, and not a trick as long as both arms run.

(history: [history/coverage.md](history/coverage.md))

### The development tooling

`tools/lib/` and `phpanta/tools/lib/` are tested by the files below, and are **deliberately outside
the coverage source**, so none of them carries `#[CoversClass]`. The figure above is a claim about the shipped site; folding in code
whose job is to shell out to `metaflac` and `ffprobe` would either drop the number or invite
contrived tests to prop it up.

- `phpanta/test/unit/CliTest.php` — the `Cli/` layer. Argument parsing is the part worth pinning:
  an unrecognised flag is refused rather than dropped in silence. It also covers the case `getopt()`
  gets wrong, flags written after operands, which is exactly how `composer coverage` invokes
  `merge-coverage`. `test/unit/CliTest.php` keeps what is this site's: every command it runs has a
  script of that name under `tools/`, and `stage-release` answers a bad command line with its usage.
- `test/unit/ReleaseFolderTest.php` — the parts of `Release/` that need no folder on disk: the
  enharmonic key parser, slug derivation, format ordering, and the shape of the emitted entry. The
  last of these `eval`s the generated block and asserts it produces a renderable `Release`, so a
  staged entry cannot be merely plausible.
- `test/unit/SoundCloudTest.php` — the upload client, against a `Transport` that answers from an
  array. Nothing has ever been sent through it for real; what is pinned is what *would* be
  — the URL, the `OAuth` scheme, every multipart field under its declared name, and the order in
  which a rotated refresh token reaches disk.
- `test/unit/ReleaseTrackTest.php` — the export port and every path `release-track` *refuses* on.
  Its uploading branch runs only on a folder that passes its preflight, which means real audio that
  `metaflac` and `ffprobe` can read; that half is exercised by running the tool.
- `test/unit/FlpTest.php` — the `.flp` reader, against projects assembled byte by byte rather than
  against a committed multi-megabyte fixture. The events worth pinning are the ones a real file
  would never show you: an event that overruns the chunk, a length prefix that runs past it, and
  one long enough to overflow into a *negative* size — which must be refused explicitly, because a
  negative size is always within bounds.
- `test/unit/MidiTest.php` — `Flp/` reading notes and `Midi/` writing them, again from projects
  assembled byte by byte. What is pinned is chosen for how it fails, which here is almost always in
  silence: both known playlist-clip widths and the refusal when neither holds.
- `test/unit/PluginsTest.php` — the length-prefixed-string scan, which produces candidates rather
  than facts and has to keep producing exactly the ones it did.
- `test/unit/PreflightTest.php` — every finding, against fixtures on disk. This is where the stems
  zip is compared against the loose folder beside it, including the zip that opens and holds
  nothing.
- `test/unit/ProjectFileTest.php` — finding the project: loose, inside a zip, or named outright by
  `--project`, and what happens when it will not parse.
- `test/unit/DspTest.php` — the `Dsp/` port, carrying `c-µdsp`'s own tests beside it: known input,
  known output, exact values pinned, with a tolerance chosen for doubles where the C compares floats.
- `phpanta/test/unit/ApiClientTest.php` — the two halves of the signed handshake checked against each
  other: `SignedRequest` builds the request and the real `ApiGate`, over a real generated keypair,
  verifies it. A disagreement between them fails closed and in silence, so the assertion is that
  they agree, with nothing in between restating the format.
- `phpanta/test/unit/ApiCallTest.php` — what `tools/api.php` shows and exits with. The exit code is the
  answer's, so a failed `health` check — a 503 carrying its report — can stop a script; and only a
  401 is explained as a refusal, and an answer that is not the admin's as a server older than
  `/admin`, because telling someone to check their key about a 503 would send them looking in
  exactly the wrong place.
- `test/unit/StageDemoTest.php` — `stage-demo`, which is the only command here that mints a
  credential. The tests that matter are not about the entry it prints: that a password verifies
  against its own hash and nothing else does, that two hundred draws are two hundred different
  strings, that **`--check` mints none at all** (a run made only to read the report would otherwise
  leave a real password on screen that no entry matches), that the plaintext never reaches the stream
  `> entry.php` captures, and that a file `ffprobe` cannot read is refused before anything is staged.
  The generator is reached by reflection so the loops cost no bcrypt — the hashing is proved once,
  separately.

  One case there is worth knowing because the obvious check does not work: **`ffprobe` exits 0 on a
  text file named `bounce v3.flac`**, reporting the codec its extension implies and `N/A` for
  everything else. `DemoSource::isReadable()` asks for a sample rate instead, which is the thing a
  file name cannot supply.

What reads a real folder is exercised by running the tool. The verify script asserts every class
under `tools/lib/` loads, which is the one thing nothing else would catch — a namespace that
disagrees with its path fails the first time somebody runs the command, and not before.

#### A number is not a measurement

PHPUnit restricts recorded coverage to what `#[CoversClass]` names: a test class that declares any
`#[CoversClass]` records coverage for *only* those classes, so a class no test file names reads as
0% however thoroughly the suite exercises it. PHP has no `--test-coverage-include-all` to report it
the other way. The trap has three shapes, and each has fired:

- **a new class nobody added** to any test's list;
- **an existing class a test forgot** — `SecurityPolicyTest` has to name `BasicChallenge` for its
  data rows to count;
- **a method whose only caller lives in a test that covers something else** — `ApiTest` names
  `UpdatePatch` and `Allow`, with a sentence saying why a file names classes that are not its subject.

So a new class needs its line, and so does a class a test exercises without being about it. The fix
is to write the assertion the class deserves and then declare it, never to add the attribute on its
own: an attribute with no test behind it moves the number and nothing else. `GuidelineTest` declares
`BareArray` and `BareString` because it constructs them; `NoDiscardTest` declares nothing because it
only reads code. (history: [history/coverage.md](history/coverage.md))

## Linting

`phpcs` (PSR-12) and `php-cs-fixer` both run clean. File headers, control structures and everything else
follow PSR-12 exactly. The only exemptions, documented in both configs, are the two sniffs that fight the
house style:

- **column-aligned parameters and call arguments** — `public string                $permalink,` in
  `SoundCloudEmbed`
- **one-line accessors** — `public function authPassword(): string { return $this->authPassword; }`

`phpcs` reports no warnings either.

Editor note: nvim's stock `nvim-lint` phpcs resolves `vendor/bin/phpcs` and its ruleset against *Neovim's*
cwd, so opening a file from outside the project silently lints it as bare PSR-12 and flags both exemptions
above. `~/.config/nvim/lua/plugins/php.lua` overrides that to resolve from the buffer's own project root.

`vendor/` and `node_modules/` are gitignored and never deployed — `deploy.sh` only ships `public/`,
`src/`, `autoload.php` and `data/`. The no-runtime-dependencies rule in `CLAUDE.md` is about what
runs on the server, and that holds: TypeScript compiles here, and the server receives the plain
`.js` it produced.

There is no linter for the TypeScript — `tsc` under `strict` is the whole check. Adding ESLint would
mean a second toolchain for a handful of small files.
