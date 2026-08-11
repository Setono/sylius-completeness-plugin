# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Project Overview

`setono/sylius-completeness-plugin` computes a **weighted, per-channel/per-locale enrichment completeness
percentage** for Sylius v1 products, persists granular per-context rows, rolls them up to a single global
score on the product and surfaces everything in the admin: a completeness dashboard, a product-grid column
with a numeric range filter, a channel × locale breakdown panel on the product show/edit pages, a rule CRUD
and a "test against a product" preview with a live expression scratchpad. Scoring rules are database-backed
and admin-managed, with three tiers of flexibility: curated checkers, developer-authored checkers (tagged
services) and ExpressionLanguage rules authored entirely in the UI.

The original build spec lives in `.notes/setono-sylius-completeness-plugin-spec.md`. The implementation has
deliberately diverged from it in places (three-lane recalculation with a dirty-flag drain instead of
per-product Messenger dispatch; `CompletenessContext` instead of `CompletenessContextSetting`; the
expression stored in the checker `configuration` instead of a dedicated column; plural rule scopes) — when
they disagree, the code and README are authoritative.

## Architecture Overview

The scoring pipeline, in order:

- **Rules** (`Model/CompletenessRule`) bind a checker `type` + `configuration` to a weight tier
  (`low`/`medium`/`high`/`critical`, resolved to floats by `Calculator/RuleWeightResolver`), optional
  scopes (channels/locales/taxons) and an optional ExpressionLanguage `condition` gate
  (`Calculator/RuleApplicabilityChecker`). The set of enabled rules is the rubric.
- **Checkers** (`Checker/`) score one criterion as a 0.0–1.0 float (binary checkers extend
  `BinaryChecker`). The `expression` checker evaluates a UI-authored expression from its configuration.
- **Expression layer** (`Expression/`) — one shared `ExpressionLanguage` for conditions and expressions.
  Helper functions live in `FunctionProvider/` and are self-documenting via
  `DocumentedExpressionFunction` (the docs feed the admin function reference and the CodeMirror
  autocompletion). Expressions are compile-validated at save time (`Validator/Constraints/ValidExpression`).
- **Calculator** (`Calculator/CompletenessCalculator`) — a pure dry-run: iterates the product's
  channel × locale contexts (`Provider/CompletenessContextProvider`), sets the product's current **and
  fallback** locale to the context locale (missing translations must read as empty, never inherit the
  default locale), gates and runs the rules, accumulates weighted scores per context and per group, and
  yields N/A (null) when no rules apply. Errored checkers count with score 0, never silently pass.
- **Rollup** (`Rollup/`) — strategies (`weighted_average` default, `minimum`, `default_channel`) collapse
  the context ratios into `product.completenessRatio`, dropping N/A and weight-0-excluded contexts.
- **Updater** (`Updater/ProductCompletenessUpdater`) — calculate + persist rows, stamp the rubric version,
  dispatch `ProductCompletenessCalculated` (with a `bulk` flag).
- **Recalculation lanes** (details in the README section "How recalculation is triggered"):
  1. *Immediate*: Sylius resource events on admin product/variant saves (`EventListener/ProductResourceListener`).
  2. *Dirty-drain*: a Doctrine `onFlush` listener (`EventListener/Doctrine/RecalculateAffectedProductsListener`)
     resolves affected products via `Doctrine/Resolver/*` and sets `completeness_dirty_at`; the cron drain
     `setono:completeness:process` (`Command/ProcessCommand`) recalculates dirty/stale products in keyset
     chunks under a Symfony Lock. Rule changes bump the rubric version
     (`EventListener/Doctrine/RubricChangeListener`), making every product stale.
  3. *Manual*: dashboard/grid buttons and `setono:completeness:recalculate`.
- **Admin/display** — controllers in `Controller/Admin/`, grids in `src/Resources/config/grids/`,
  view models in `ViewModel/` (built by `CompletenessPanelFactory`), Twig runtime in `Twig/`,
  threshold color resolution in `Resolver/ThresholdResolver` + `Display/ThresholdColor`.

### Dependency-injection conventions

- **XML only** for service definitions (`src/Resources/config/services/*.xml`) and Doctrine mappings
  (`src/Resources/config/doctrine/model/*.orm.xml`). No autowiring/autoconfiguration.
- Service ids are **FQCNs**, with interface → concrete `<service ... alias="...">` aliases. Omit the
  `class` attribute when it equals the service id.
- Extension points are **explicit tags collected by compiler passes** (`DependencyInjection/Compiler/`) —
  never `tagged_iterator`. Supported tags: `setono_sylius_completeness.checker`,
  `….checker_configuration_form_type`, `….expression_function_provider`,
  `….affected_products_resolver`, `….rollup_strategy`.
- Sylius resources: `completeness_rule`, `product_completeness`, `context`, `rubric_version`
  (see `DependencyInjection/Configuration.php`). Tables use the `setono_sylius_completeness__` prefix; the
  host product table gains `completeness_ratio`, `completeness_rubric_version` and `completeness_dirty_at`
  via `ProductCompletenessAwareInterface` + `ProductCompletenessAwareTrait`.

## Code Standards

Follow clean code principles and SOLID design patterns when working with this codebase:
- Write clean, readable, and maintainable code
- Apply SOLID principles (Single Responsibility, Open/Closed, Liskov Substitution, Interface Segregation, Dependency Inversion)
- Use meaningful variable and method names
- Keep methods and classes focused on a single responsibility
- Favor composition over inheritance
- Write code that is easy to test and extend

### Testing Requirements
- **Everything MUST be tested** — every piece of new functionality must be covered by either a unit test or a functional test (booting `tests/Application`). Prefer unit tests for isolated logic; use functional tests for what unit tests can't cover: container wiring, Doctrine mappings/listeners, grids, routes and controllers
- **Functional tests are tagged `@group functional`** and need a database (`APP_ENV=test`, so `acme_sylius_skeleton_test` by default). Unit-only runs use `composer phpunit -- --exclude-group functional`; CI runs the functional group in a separate job with a provisioned database
- **Additionally verify with Playwright whenever possible** — if the functionality has any admin/shop UI surface, verify it end-to-end against the running test application (see [UI Verification](#ui-verification)) on top of the automated tests. Durable browser specs live in `tests/e2e` (Playwright, runs in CI); ad-hoc verification uses the Playwright MCP
- Follow the BDD-style naming convention for test methods (e.g., `it_should_do_something_when_condition_is_met`)
- **MUST use Prophecy for mocking** - Use the `ProphecyTrait` and `$this->prophesize()` for all mocks, NOT PHPUnit's `$this->createMock()`
- **Form testing** - Use Symfony's best practices for form testing as documented at https://symfony.com/doc/current/form/unit_testing.html
  - Extend `Symfony\Component\Form\Test\TypeTestCase` for form type tests
  - Use `$this->factory->create()` to create form instances
  - Test form submission, validation, and data transformation
- Ensure tests are isolated and don't depend on external state
- Test both happy path and edge cases
- Mutation testing runs in CI via Infection (`vendor/bin/infection` locally) — keep new logic mutation-resistant (assert values, not just invocations)

### UI Verification
- **All UI changes MUST be verified using the Playwright MCP** - After making any change that affects the rendered UI (templates, forms, styling, layout, flash messages, etc.), use the Playwright MCP to navigate the running test application and confirm the change renders and behaves as expected
- Run the test application (see [Test Application](#test-application)) and use the Playwright MCP `browser_navigate`, `browser_snapshot`, and `browser_take_screenshot` tools to inspect the affected pages
- Verify both the visual result and the interactive behavior (e.g. submitting forms, triggering flash messages)
- For UI behavior worth keeping regression-proof, add or extend a spec in `tests/e2e` (see `tests/e2e/README.md`)

## PHP Version

This plugin targets **PHP 8.1** for local development. A committed `.php-version` file (`8.1`) pins the version, and the Symfony CLI honors it: in this directory `symfony php` and `symfony composer` automatically use PHP 8.1 — no matter which PHP is globally `brew link`ed.

On the maintainer's machine, `php` and `composer` are aliased to `symfony php` / `symfony composer` (in `~/.zshrc`), so `composer update`, `composer analyse`, `php vendor/bin/phpunit`, etc. transparently run on 8.1 here. Caveats:
- Aliases only apply to interactive commands whose first word is `php`/`composer`. Tools run directly via their shebang (e.g. `vendor/bin/phpunit` **without** a leading `php`) use the globally linked PHP instead — prefix them with `php` to route through 8.1.
- `composer.json` is intentionally **not** pinned via `config.platform.php`, because CI must resolve/test against the full matrix of supported PHP versions (8.1–8.3, lowest + highest deps, Symfony ~6.4).

To run a command against a different PHP version locally (matching CI), bypass the aliases with `command` after switching the linked version:

    command composer update
    command php vendor/bin/phpunit

## Development Commands

Based on the `composer.json` scripts section:

### Code Quality & Testing
- `composer analyse` - Run PHPStan static analysis (level **max**)
- `composer check-style` - Check code style with ECS (Easy Coding Standard)
- `composer fix-style` - Fix code style issues automatically with ECS
- `composer phpunit` - Run PHPUnit tests (add `-- --exclude-group functional` to skip the database-backed ones)
- `vendor/bin/rector process --dry-run` - Rector (CI runs it; fix findings before pushing)
- `vendor/bin/infection` - Mutation tests

### Static Analysis

#### PHPStan Configuration
PHPStan is configured in `phpstan.neon` with:
- **Analysis Level**: max (strictest)
- **Extensions**: Auto-loaded via `phpstan/extension-installer`
  - `phpstan/phpstan-symfony` - Symfony framework integration
  - `phpstan/phpstan-doctrine` - Doctrine ORM integration
  - `phpstan/phpstan-phpunit` - PHPUnit test integration
  - `jangregor/phpstan-prophecy` - Prophecy mocking integration
- **Symfony Integration**: Uses console application loader (`tests/PHPStan/console_application.php`)
- **Doctrine Integration**: Uses object manager loader (`tests/PHPStan/object_manager.php`)
- **Exclusions**: `tests/Application`
- **No baseline** — instead a few targeted, commented `ignoreErrors` entries (model-layer doctrine
  identifier rules and two lowest-deps-matrix quirks). Prefer fixing over ignoring; if an ignore is
  unavoidable, scope it narrowly and comment why

### Test Application
The plugin includes a full Sylius application in `tests/Application/` for development, functional tests, the Playwright e2e suite and manual testing:
- Requires MySQL/MariaDB on `127.0.0.1` (root, no password by default); database names default to `acme_sylius_skeleton_<env>` — override `DATABASE_URL` in `tests/Application/.env.local` if needed
- Setup and serve: see the README's [Test application](README.md#test-application) section (assets via `yarn install && yarn build` + `bin/console assets:install public`, then database create/schema, `default` + `setono_sylius_completeness` fixtures, `setono:completeness:recalculate --all`, `symfony server:start --port=8033 --no-tls`)
- Port **8033** is the convention — the Playwright e2e config defaults to `http://127.0.0.1:8033`
- **Sylius Backend Credentials**: Username: `sylius`, Password: `sylius`

## Bash Tools Recommendations

Use the right tool for the right job when executing bash commands:

- **Finding FILES?** → Use `fd` (fast file finder)
- **Finding TEXT/strings?** → Use `rg` (ripgrep for text search)
- **Finding CODE STRUCTURE?** → Use `ast-grep` (syntax-aware code search)
- **SELECTING from multiple results?** → Pipe to `fzf` (interactive fuzzy finder)
- **Interacting with JSON?** → Use `jq` (JSON processor)
- **Interacting with YAML or XML?** → Use `yq` (YAML/XML processor)

Examples:
- `fd "*.php" | fzf` - Find PHP files and interactively select one
- `rg "function.*validate" | fzf` - Search for validation functions and select
- `ast-grep --lang php -p 'class $name extends $parent'` - Find class inheritance patterns

## Translations

- `en` is the authoritative source of truth; the plugin ships 16 catalogs (`en` plus `cs`, `da`, `de`, `es`, `fi`, `fr`, `hu`, `it`, `nl`, `no`, `pl`, `pt`, `ro`, `sv`, `uk`) in `src/Resources/translations/`
- Three domains: `messages` (UI labels, form labels/help, function reference), `flashes` (success/error flash messages), `validators` (constraint messages)
- Keys live under `setono_sylius_completeness.` (`ui.*`, `form.*`, flash and validator keys) — when adding a key, add it to **all 16** catalogs of the domain (English text is an acceptable placeholder for locales you can't translate; the translator falls back to `en` anyway)
