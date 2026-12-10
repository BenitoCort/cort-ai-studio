# AI Page Builder — architecture, compatibility and operation

AI Page Builder creates and edits Classic and Flexbox Elementor pages using the site's registered native widgets, an editable draft preview and explicit approval. It uses Cort AI Studio's existing OpenAI settings, media service and usage accounting.

## Files and responsibilities

```text
cort-ai-studio.php             Namespace-aware autoloader
src/Plugin.php                 Registers the additional module
src/Admin.php                  Shared dashboard navigation URLs
src/PageBuilder/
  Module.php                   Admin menu, assets, dashboard metrics, preview observation
  Rest.php                     Authenticated page/operation endpoints
  Service.php                  Operation lifecycle, OpenAI orchestration, approval, recovery
  Adapter.php                  Contract for future builder integrations
  PlanEngine.php               Contract for builder-specific AI plan generators/compilers
  Support.php                  Builder-independent errors and canonical fingerprints
  ElementorAdapter.php         Elementor reading, validation, rendering, saving, fingerprints
  Blueprint.php                AI schema, constrained changes, native widget compilation
  CreatePagePlan.php           Unified design and copy, section layouts, verified destinations
  Models.php                   Create Page model and reasoning choices
  DesignPlanning.php           Optional plan-engine contract for the visual planning stage
  DesignDirection.php          Strict art-direction schema, palette/scale validation
  ElementorCapabilities.php    Registered classic widgets, control contracts, provider metadata
  WidgetContracts.php          Reviewed controls, repeater fields, AI briefs and fallback descriptions
  ClassicWidgets.php           Bounded native content adapters for composite/advanced classic widgets
  DraftForm.php                Blocks unconfigured generated forms through native validation hooks
  VisualCompiler.php           Native visual roles, compositions and responsive controls
  MediaSelection.php           Context scoring, deduplication and attachment assignment
  ImagePlaceholder.php         Native empty media settings, layout wrapper and section counts
  DesignQuality.php            Deterministic checks before saving generated compositions
  PreviewBackup.php            Temporary drafts, transactions, original snapshots, restoration
  Repository.php               Per-operation journal and usage aggregates
views/page-builder.php         Page selection, instructions, review, approval, operation history
assets/page-builder.js         Browser workflow and real preview controls
assets/page-builder.css        Scoped admin layout
assets/page-design.css         Empty image proportions, preview labels, focus and reduced motion
tests/fixtures.php             Synthetic page plans
tests/visual-fixtures.php      Five-section cafe test content, not a production template
tests/visual.php               Native visual CSS, patterns, media and document-layout checks
tests/classic-widgets.php      Composite widgets, PRO Elements, form guard, Atomic and restoration
tests/widget-capabilities.php  Provider-independent contract tests without official Pro constants
tests/integration.php          Guarded disposable-WordPress integration suite
tests/compatibility.php        Missing/unsupported Elementor feature-gate checks
tests/http-preview.mjs         Real HTTP/frontend preview and approval checks
tests/image-placeholders-browser.mjs Responsive preview and image selection/save in Elementor
tests/local-router.php         Explicitly isolated loopback test-server fixture
tests/mock-provider.php        Synthetic provider for the HTTP test server only
docs/page-builder.md           This guide
```

The existing `src/Writer.php`, `Article.php`, `Drafts.php`, `Jobs.php`, `Images.php`, `OpenAI.php`, `Settings.php`, `Usage.php`, `Sources.php`, `Text.php`, writer view and Blog Writer JavaScript are not refactored. Settings only relabels the existing spending limit to explain that it applies to both modules. The new module reuses `Settings`, `OpenAI`, `Usage` and the existing `Images` media persistence service.

`Service` and `PreviewBackup` depend on the `Adapter` and `PlanEngine` contracts, not on Elementor PHP classes or metadata names. Elementor-specific document creation, cloning, restoration, metadata invariants and native compilation stay in `ElementorAdapter`/`Blueprint`. A future builder requires its own adapter and plan engine plus module wiring; no Divi/WPBakery/Gutenberg adapter is supplied here.

## Lifecycle

1. Select an ordinary WordPress page or choose **Create New Page**. Existing non-Elementor pages are not automatically converted. The adapter reads the saved main document, not an unreviewed autosave.
2. Read the hierarchy and a bounded outline: IDs, widget types, labels, content, media references, local/global colors, typography, spacing, responsive settings, animations and CSS identifiers. Arbitrary custom CSS and executable widget content are not sent to the model. The active kit supplies global color/font references; it is read, never edited by this module.
3. Persist an operation with a UUID, user, page, model, options, original snapshot, profile and rate/budget snapshot. Only one unfinished proposal per requesting user is allowed. Blog Writer's site-wide active slot is independent.
4. Create Page requests its design and copy together in one strict Responses API call. Add Section uses separate visual direction and composition requests. The operation records usage for each completed response. Edit and Update Content request scoped widget changes. Remove and Reorder run without a text request. In-flight operations resume with the plan format they started with.
5. Resolve the planned image placements against selected or relevant Media Library attachments. Compile the native controls and validate scope and design before optional image charges. Discard unused image plans. Create a separate native Elementor **draft** and persist the selected template through the document settings API. Generate only the authorized photos used by the plan, then recompile with their attachments. Unassigned placements and failed requests leave editable Image widgets.
6. Save through Elementor's document API, compare the stored tree to the proposed tree, and render it with Elementor's frontend renderer. Any discarded/changed setting causes rejection. No original page has been written at this point.
7. Open the WordPress frontend preview in the iframe or a separate tab. The Page Builder preview labels empty image slots for the authorized reviewer and acknowledges the rendered fingerprint at `wp_footer`. The desktop, tablet and mobile controls change the preview viewport width.
8. The user checks the approval box and clicks **Apply approved changes**. The server requires capabilities, REST nonce, reviewed fingerprint and explicit approval, then verifies that the preview, original, Elementor version and design system have not changed.
9. For an existing page, persist a backup before writing, lock its post/metadata rows in an InnoDB transaction, recheck editor locks and the source fingerprint, save through Elementor and verify the result. Preserve the page's title, slug, status, document settings and unrelated elements. New pages become normal editable drafts; they are never automatically published.
10. Retain the journal, usage and backup identifier. **Restore previous version** is separately approved and only succeeds if the document still matches the applied version. An interrupted apply/restore is reconciled from saved state; uncertain or conflicting states are not silently overwritten.

The browser advances generation in separate REST requests. Closing it pauses subsequent stages; return and use **Resume / Verify**. There is no cron worker or webhook in this MVP. A dispatched request whose result cannot be confirmed is not automatically repeated. Such usage is marked incomplete.

## Supported operations

| Operation | Implemented behavior |
| --- | --- |
| Create New Page | Title, slug and 1–12 planned native sections. Grids support up to eight items with two to four desktop columns. The proposal includes responsive styles, a section plan, editorial notes and optional secondary motion. Pages are saved as drafts. |
| Add Section | One new section at start/end or before/after a selected top-level section. Existing elements and IDs are retained. |
| Edit Existing Section / Update Content | Change supported heading text, text-editor paragraphs, button labels, links and image references inside one selected section. Existing layout, responsive controls and other settings are retained. |
| Remove Section | Remove the selected top-level section and its children after preview and approval. Removing the last section is blocked. |
| Reorder Sections | Move a selected top-level section without rebuilding its contents. Position controls are authoritative; free text is not interpreted for this deterministic operation. |
| Preview / Apply / Restore | Real Elementor frontend preview, explicit approval, journaled original snapshot, conflict detection and restoration. |

Generation can use twenty reviewed classic widget contracts when registered: `heading`, `text-editor`, `button`, `image`, `icon`, `icon-box`, `image-box`, `icon-list`, `accordion`, `toggle`, `tabs`, `counter`, `image-carousel`, `image-gallery`, `gallery`, `call-to-action`, `flip-box`, `animated-headline`, `slides` and `form`. Their actual native controls/repeater fields determine eligibility, independently of provider branding. There is no giant HTML widget and no fake testimonial/statistics generator. Missing business information must be omitted. AI output still requires editorial review.

New compositions use Flexbox when Elementor's container feature is active and classic sections/columns otherwise. Flexbox uses native `flex_gap`, gap-aware proportional widths and responsive wrapping. Classic uses a native section/column/inner-section hierarchy, proportional widths, column margins and widget spacing. Existing deeper hierarchies can be inspected and preserved, subject to validation, limits and available widgets. Any provider can supply a matching reviewed widget contract, including PRO Elements. Other registered classic widgets are inventoried and can remain unchanged if Elementor preserves their data exactly; automatic generation needs an explicit content adapter. Missing widget plugins block writes. Scoped AI content updates remain limited to the existing supported text/link/image fields; composite repeaters and integration settings are editable in Elementor.

## Create Page in 1.3.4

The brief, site profile, kit, media metadata and registered widget and effect contracts drive the plan. The model chooses section purpose, pattern, copy, headings, media, background, spacing, alignment and CTA. The compiler determines their native Elementor representation and validates the result before creating a draft.

The form offers Automatic, Modern, Classic, Elegant, Minimalist and Bold. Automatic asks the model to choose from the same five styles based on the brief. An explicit selection takes priority. Each style guides the layout and backdrop choices and sets native ranges and values for typography, spacing, widths, corners, buttons, shadows and gradient intensity. Configured kit colors and fonts supply the brand base. Previously queued operations resume with their stored format.

| Pattern | Native composition |
| --- | --- |
| Split hero and editorial | 62/38, 50/50 or 42/58 columns. The image can sit on either side. The brief can choose to stack on tablet. Mobile puts the copy first. |
| Editorial introduction and image feature | Separate heading and prose columns for an introduction. A feature pairs a large photo with copy, details and an optional action. |
| Cover and centered hero | A constrained content column with a photographic background and dark overlay or a text-led composition. A cover awaiting its photo uses a responsive split with the original copy and an empty Image widget. |
| Services, cards and features | Image-led services and responsive grids with filled, outlined or open surfaces. A lead card can use a broader column. Tablet uses two columns and mobile uses one. |
| Benefits and timeline | A side introduction with a vertical list of benefits separated by horizontal rules or numbered milestones on a vertical rule. |
| Steps and alternating process | Numbered groups in a grid or alternating steps with a photo or number panel and a separate copy area. |
| Team | Native portrait and text groups for names supplied in the brief or profile. |
| CTA band | Copy and a separate Button widget aligned side by side on desktop, then stacked. Solid and gradient treatments support contrast. |
| Content, gallery and highlight | A flexible body for editorial copy and registered classic components. |

The normalizer varies consecutive grids with matching geometry and card treatments. The status report lists the visual style, the purpose and layout of each section, and the facts the editor still needs. When a requested section has no usable copy, the draft shows the specific information needed. Buttons use supplied links, published pages detected on the site or verified local anchors. A CTA with a label and a missing destination stays in the draft as an unlinked Button widget with a configuration notice. Display and card headline sizes use native responsive values with the chosen kit font. Elementor’s document settings hide the theme title so the generated H1 can lead the page.

### Image placements in 1.3.6

The plan decides where images serve the brief and records a subject and crop for each placement. **Do not generate images** disables the OpenAI Images endpoint for the proposal. **Select / upload images** and **Also find relevant images in Media Library** still control which attachments are available for the plan. A resolved image retains its Media Library reference and attachment alt text, with a page-specific fallback when applicable. Failed image requests retain their placement and show a warning.

In Elementor 4.4.0, removing an image in the native media control saves `settings.image` as `{"url":"","id":""}`. The compiler writes that same value to each pending `image` widget. The explicit empty value overrides the default image that Elementor supplies when adding a blank Image widget from its panel. The widget keeps its native alignment, crop, radius and responsive settings. Select the named Image widget in Elementor's **Structure** panel, then use **Choose Image** to assign a Media Library item. [Elementor media control](https://developers.elementor.com/docs/editor-controls/control-media).

Elementor skips the Image widget's image markup for an empty URL in both the frontend renderer and the editor template. Cort AI Studio keeps the generated widget's empty native wrapper and gives it a bounded aspect ratio. Flexbox and classic columns retain their widths, padding and responsive layout. The authenticated Page Builder preview outlines and labels the slots. A normal draft preview or published page renders the reserved space without labels, captions or placeholder files. The result counts the empty native widgets and lists the sections where they were added.

Gradient stops are editable local colors derived from the palette. Gradients and the first full-background hero use Elementor’s native lazy-load exemption to keep their backgrounds visible with the copy. The motion setting can disable motion for the entire proposal. Subtle entrance effects apply to secondary, unlinked media and icons when registered. Headings and primary actions are visible on load. The frontend accessibility stylesheet respects reduced motion.

Create Page offers GPT-6.1 Terra and GPT-6.2 Sol alongside the existing GPT-6 Luna option. Both accept Low, Medium, High, Extra high and Max. Terra also accepts None. A Sol access error prompts the user to select Terra. Sol estimates use standard USD rates of $2.00 uncached input, $0.10 cached input and $10.00 output per million tokens. [Terra model documentation](https://developers.openai.com/api/docs/models/gpt-6.1-terra), [Sol model documentation](https://developers.openai.com/api/docs/models/gpt-6.2-sol), [reasoning levels](https://developers.openai.com/api/docs/guides/deployment-checklist).

## Visual generation for Add Section and earlier proposals

`DesignDirection` defines art direction, eight palette roles, confirmed kit font IDs, a type scale, spacing, content width, image strategy, motion and section purposes. Invalid colors/scales/fonts fail; low-contrast palette foregrounds are adjusted. Font family/weight can be copied from a confirmed kit entry while local responsive sizes remain editable. The kit itself is never changed. Section and card foregrounds are checked again against their actual solid backgrounds.

The eleven bounded patterns are centered, split, background, overlay, asymmetric, content, features, cards, gallery, highlight and CTA. Their column order, proportions, content and media come from each business brief. Native settings implement backgrounds/overlays/gradients, radius, normal/hover shadows, image crops, line height, letter spacing, button states and responsive padding. Card headings have a compact role. Mobile buttons can fill their column. Carousels use three/two/one visible slides and no autoplay.

Motion is `none` or `subtle`: native entrance fades with bounded stagger, native image hover and capability-gated card transforms. Popover/switcher values are taken from native control contracts. Motion-free styles use static alternatives for Flip Box/Animated Headline and counters start at their final value. Carousels/Slides do not autoplay. The small frontend stylesheet adds focus indicators and respects `prefers-reduced-motion`; it contains no model-generated design CSS. Advanced scrolling/parallax Motion Effects are not authored. Atomic remains excluded.

Media selection uses title, alt, description, requested subject and role. Optional automatic library searches are bounded and run against the initial brief and later component subjects. Only readable image attachments are candidates. Attachments and canonical file URLs are deduplicated across generated components. Users can explicitly allow reuse. Missing inline and background photos become editable native Image placements. Generated images have at most two authorized slots.

New-page layout choices are Default, Elementor Full Width and Elementor Canvas, with an automatic option constrained by the design brief. Canvas is intended for explicitly standalone pages and hides the document title. Full Width keeps the theme header/footer. Existing pages always preserve their document template/settings through preview, application and restoration. No theme or Theme Builder setting is changed.

`DesignQuality` checks exactly one generated H1 on create, skipped heading levels, duplicate/newly colliding anchors, fragment destinations, solid text contrast, composition variety, responsive/styled element counts, distinct images and placeholders. Native controls/widgets are checked by the compiler before saving. Spacing, proportions and typography are bounded at planning/compilation. The report deliberately does not assign a visual-quality score: photographic contrast, semantic image relevance, actual wrapping and theme/browser behavior require the real preview. A saved JSON round trip alone does not prove a control affects CSS.

## Compatibility and official APIs

### Capability-based classic widgets in 1.3

The previous advanced-widget gate in `ElementorCapabilities` required `ELEMENTOR_PRO_VERSION`, and the adapter/admin displayed that constant as an official-Pro version. PRO Elements also defines it, so it was unsuitable for provider identity or authoring eligibility. No production eligibility check now requires that constant or a plugin name. Native `_elementor_pro_version` metadata is still preserved with backups.

`widgets_manager->get_widget_types()` supplies the actual runtime inventory. `WidgetContracts` checks control IDs/types and repeater field IDs/types; `ElementorCapabilities::set()` writes only exposed controls and checks enum/toggle values where available. Frontend control metadata can omit option lists, so the known Animated Headline highlight default is accepted as evidence. Carousel autoplay supports the actual Select/Switcher variants. Optional typography properties absent from a group are inherited instead of inventing controls. `ClassicWidgets` maps only bounded, sanitized content; the model never supplies raw native settings.

The panel separates provider information from capability: Core version, active PRO Elements/official Pro metadata, Classic/Flexbox support, generation-ready widgets, all other registered/unavailable widgets, fallback descriptions and unsupported features. Provider versions also participate in preview fingerprints so changing the provider invalidates a previously reviewed proposal. An unidentified compatible provider does not lose eligibility. Installed plugins are not activated or changed by this module.

The fourteen reviewed Core contracts cover Heading, Text Editor, Image, Button, Icon, Icon Box, Image Box, Icon List, Accordion, Toggle, Tabs, Counter, Image Carousel and Basic Gallery. Six additional contracts cover Advanced Gallery, Call to Action, Flip Box, Animated Headline, Slides and Form. They are enabled only when actually registered and compatible, including through PRO Elements. Other registered widgets need an explicit authoring adapter; they are not blindly serialized.

Composite content uses up to eight bounded `entries` or form fields. Tabs and accordions receive plain titles and escaped paragraph content. Counters accept bounded confirmed integer values with prefix and suffix. Advanced Gallery has native 3/2/1 columns. Basic Gallery keeps native or theme tablet behavior. A gallery or carousel with unresolved media uses native Image widgets for each placement, including any attachments already assigned. Image Box, photo CTA, and Slides with unresolved photos use static Image, Heading, Text Editor and Button widgets as appropriate. With resolved media, the registered native controls still support these composites. Flip Box and Animated Headline use static alternatives for motion-free designs. Native Slides never autoplay.

Forms are classic native widgets with text/email/tel/textarea fields. New forms explicitly clear the provider's default submit actions, which can include email/database storage. They have a `cort-ai-draft-form` class and a native form-validation hook prevents successful submission until actions are configured in Elementor. The native hook name is shared by PRO Elements and the compatible Forms API; it does not require the official plugin. Existing ordinary forms are untouched. Recipients, storage, webhooks, CRM/payment/upload fields and external integrations are not generated. Configure legitimate delivery, privacy and spam controls manually in Elementor before publishing a form.

Atomic is excluded by native class capabilities, widget IDs, node structure and typed `$$type` properties. Mixed Atomic/classic pages fail closed. New data remains V3 widgets with classic sections or Flexbox containers. No Atomic global setting, component, conversion or typed-props schema is used. The Core version eligibility range remains 3.21–4.4 pending separate review of later releases; the presence of a newer Atomic implementation does not grant support.

The runtime write gate accepts Elementor **3.21.x through 4.4.x**, only for classic/Flexbox document structures and available public methods. Releases below 3.21 or at/above 4.5 are disabled pending review. This version range is an eligibility gate, not certification of every patch release, theme or addon.

Mechanisms used:

- `Plugin::$instance->documents->get($id, false)` and `Document::get_elements_data()` to read a main document.
- `documents->create('wp-page', …)` to create a native preview document.
- `Document::set_is_built_with_elementor()` and `Document::save(['elements' => …])` to persist native elements. Elementor handles its save hooks, versioning, plain-text content and generated caches.
- `frontend->get_builder_content_for_display($id, true)` for server-side render verification and the normal WordPress frontend for the visual preview.
- `elementor/frontend/widget/should_render` preserves generated empty Image wrappers. `elementor/frontend/the_content` and `wp_footer` add authenticated preview feedback and acknowledge the rendered document.
- `Core\Files\CSS\Post::create($id)->delete()` to invalidate generated document CSS after restoring or rolling back.

Maintenance-sensitive details: classic widget control IDs, `_elementor_data`, `_elementor_page_settings`, template/version metadata, generated cache keys, global reference formats and responsive control suffixes. These are isolated in the adapter/compiler and must be reviewed when raising the version gate. Normal writes use the document API. Exact snapshot restoration additionally restores only server-owned, whitelisted Elementor metadata and the page template/thumbnail references, then invalidates generated caches. It does not accept arbitrary metadata from the client or AI. Standard WordPress revisions alone are not used as the backup.

Atomic V4 is **detected and read-only**. Its typed props (`$$type`/`value`), versioned widgets, interactions and style variants/classes are a different data model. An Atomic or mixed Atomic/classic document is not silently converted. Enabling Atomic globally does not by itself block an entirely classic/Flexbox page. Advanced full-page/structural redesign is disabled; the available alternative is adding native sections, updating scoped content, removing/reordering, or performing the advanced redesign manually in Elementor on a staging copy.

The official Elementor MCP uses externally authorized MCP clients and WordPress AI Abilities, with its own enablement, application-password authorization and version requirements (the reviewed official setup describes WordPress 6.8+ and Elementor 4.3+). Its current focus is Atomic layouts. It is not an automatically available PHP editing service and would introduce a separate integration/authentication path. This plugin neither enables MCP nor creates application passwords. MCP/Atomic authoring is deferred rather than advertised as implemented.

Primary references reviewed for this implementation:

- [Elementor data structure](https://developers.elementor.com/docs/data-structure/), [containers](https://developers.elementor.com/docs/data-structure/container-element), [responsive data](https://developers.elementor.com/docs/data-structure/responsive-data), [global styles](https://developers.elementor.com/docs/data-structure/global-styles).
- [Document model](https://github.com/elementor/elementor/blob/main/docs/core/base/document.md) and [Document source](https://github.com/elementor/elementor/blob/main/core/base/document.php); local installed sources 3.21.5, 3.30.0 and 4.4.0 were also inspected/tested.
- [Atomic elements](https://developers.elementor.com/docs/data-structure/atomic-elements), [Atomic widgets](https://developers.elementor.com/docs/data-structure/atomic-widgets), [Atomic props](https://developers.elementor.com/docs/data-structure/atomic-prop-values), [Atomic styles](https://developers.elementor.com/docs/data-structure/atomic-styles.html).
- [Official MCP connection requirements](https://elementor.com/help/how-to-connect-elementor-to-an-ai-tool-using-mcp/) and [official MCP scope](https://elementor.com/mcp/).

## Security, persistence and costs

REST prefix: `cort-ai-studio/v1/page-builder`. Routes expose status/history, paginated page search, page inspection, operation creation/read/advance, approval, discard and restore. Every route checks page-editing capabilities plus `X-WP-Nonce`; operation access also checks owner/admin and page permissions. Uploads require `upload_files`. Existing media must be readable image attachments; the model cannot invent media IDs or fetch remote images.

The independent `{prefix}cort_ai_pb_operations` table stores dates, user/page IDs, operation, model, state/result, preview ID, leases, measured tokens, images, estimated cost, incomplete-usage flag and backup state. Backup IDs have the form `PB-{operation_id}`. The dashboard retains all article statistics and adds separate page-operation totals; the module shows the latest 15 operations. Costs use the same `Usage` rates, cache-token handling, Images usage and budget configured in Settings. The existing per-article limit also applies per page proposal. It is an estimate, not an API billing hard cap. `0` disables it.

Safety checks include bounded payloads (44 KB submitted form, 90 KB AI request, 650 native nodes, depth 18), allowed widgets/fields/styles, safe links and escaped generated text. Generated shortcodes are removed. Unrelated content is retained; malformed structures, missing widgets, Atomic structures and unconfirmed round trips fail closed. PHP logs contain operation IDs and exception classes, not API keys or raw provider responses. Instructions/profile/page data are treated as untrusted prompt context and are never executed.

Application/restoration requires InnoDB posts/postmeta tables. The journal uses leases to prevent duplicate execution; transactions and fingerprints guard document writes. Open editor locks (including the same user's other tab) and newer autosaves block application. External custom code that ignores WordPress locks, triggers irreversible external effects in save hooks, or modifies documents after a completed transaction cannot be controlled by this plugin; conflict checks prevent a later automated restore from erasing such changes.

Journals/backups and preview drafts are retained for review; no automatic retention purge is implemented. Temporary proposals are labeled in the WordPress page list and cannot be published through the normal WordPress save flow; approval accepts new pages as ordinary drafts. Discarding trashes an unapplied preview. Generated attachments remain in Media Library, including after restore/discard. Existing shared attachment alt text is not silently changed: manage it in the standard media selector. Generated attachments receive the requested alt text. Changing global kit settings, Theme Builder templates or site headers/footers is outside this release, as are Divi and WPBakery. Per-document layout selection applies only to new pages.

## Using the module

1. Install/activate Elementor and configure Cort AI Studio's existing OpenAI Settings and Website Content Profile. Review the shared spending limit for longer page requests.
2. Open **Cort AI Studio → AI Page Builder**. Create a page or search/select an existing Elementor page. Review compatibility notices and its named/ID hierarchy.
3. Choose the operation. Select the target section and insertion anchor where applicable. For a new page supply title and optional slug. Close any WordPress/Elementor editor tab for the source page and let its edit lock expire.
4. Write instructions. Choose a layout for a new page, keeping Default when its theme header/footer are desired. Optionally select/upload Media Library images or enable contextual library reuse; repeated images are disabled unless explicitly allowed. Image generation remains optional (one/two images). Select model/reasoning. No extra API key is required.
5. Click **Generate / Preview Proposal**. Review the proposed changes, tokens, costs and any pending image counts by section.
6. Load the real preview. Inspect desktop/tablet/mobile widths. A theme must render Elementor content and call `wp_footer`; if it does not, automatic approval remains disabled. Opening the preview in a new tab also works; return and refresh operation status.
7. Check the approval box and apply. New pages remain drafts. For existing published pages, approval writes the reviewed change while retaining publication status.
8. Open **Edit in Elementor** to fill the pending Image widgets from Media Library and save the draft. To restore before making further edits, open the operation in history, approve restoration and click **Restore previous version**. If the page has since changed, review the newer version and resolve the conflict in Elementor.

## Verification

Run syntax checks with the project's PHP version and `node --check assets/admin.js` / `node --check assets/page-builder.js`.

Integration tests are destructive **only to their explicitly disposable test installation**. They create synthetic pages, attachments/users, save test settings and intercept all OpenAI requests. They must never be pointed at a real site. No real OpenAI generation or billing is performed by this suite.

Prepare a separate local WordPress installation, activate Elementor and this plugin, and create administrator `cort_test_admin`. Its config must explicitly define `WP_ENVIRONMENT_TYPE` as `local` and `CORT_AI_PB_TEST_INSTALLATION` as `true`. Place a `.cort-ai-studio-test` file in that WordPress root containing exactly `CORT_AI_STUDIO_ISOLATED_TEST`. Without these gates the CLI suite refuses to run.

```powershell
$env:CORT_AI_TEST_WP_ROOT = 'C:\path\to\disposable\wordpress'
$env:CORT_AI_TEST_JPEG = 'C:\path\to\disposable\fixture.jpg' # valid JPEG required for the complete visual/media suite
php -d memory_limit=512M tests/integration.php
```

The suite covers native classic/Flexbox round trips and rendering, draft creation, enforced approval, add/update/remove/reorder, exact backup restoration, concurrency conflicts, rollback after altered saves, locks, preview tampering, Atomic rejection, unsafe links/shortcodes/scope, idempotency, uncertain API calls, image failures/persistence/alt text, budget, nonces/capabilities and original Blog Writer orchestration/SEO/usage. Visual cases exercise all eleven patterns in both layouts, actual generated CSS/markup, responsive settings, motion toggles, controlled media matching/deduplication, missing-media placeholders, invalid directions, anchor collisions, document templates and unused-image billing. It restores the original REST bootstrap callbacks between simulated requests because Elementor's internal simulated server removes them in a single long-running CLI process.

For the separate HTTP test, copy `tests/mock-provider.php` into the disposable installation's `wp-content/mu-plugins`, and keep this plugin's `tests/fixtures.php` available. Use a dummy API key and a sufficient test budget in that installation. With the same environment variable and test markers, start PHP's development server on loopback only:

```powershell
php -d memory_limit=512M -S 127.0.0.1:8097 -t $env:CORT_AI_TEST_WP_ROOT tests/local-router.php
# In another terminal:
$env:CORT_AI_TEST_HTTP = 'http://127.0.0.1:8097'
node tests/http-preview.mjs
```

Set the disposable installation's `WP_HOME` and `WP_SITEURL` to that loopback origin. The router creates only the disposable `cort_test_admin` session and refuses non-loopback callers/non-test installations. Never deploy these fixtures as server configuration. The HTTP suite checks admin assets, nonce protection, native frontend rendering and footer acknowledgement, blocked unreviewed application, draft-only creation, original isolation, reorder, approval, backup and restoration. Browser interaction/visual QA is a separate check.

If the PHP development server cannot write to its default request directory, set both `upload_tmp_dir` and `sys_temp_dir` to a writable test folder with `-d`. Elementor's editor can send large save requests that PHP buffers to disk.

Run the browser test after `integration.php` and `http-preview.mjs` on the same isolated site. The integration suite uploads the `Bicycle workbench` fixture used by the Elementor Media Library test. Provide a local Playwright installation and a Chromium executable. Both are test dependencies.

```powershell
$env:CORT_AI_TEST_PLAYWRIGHT = 'C:\path\to\playwright-core\index.mjs'
$env:CORT_AI_TEST_CHROME = 'C:\Program Files\Google\Chrome\Application\chrome.exe'
node tests/image-placeholders-browser.mjs
```

```powershell
php tests/compatibility.php absent
php tests/compatibility.php 3.20.0
php tests/compatibility.php 4.5.0
```

Recorded 1.2 validation: **29 cases passed, zero failures on each of Elementor 3.21.5, 3.30.0 and 4.4.0** (87 passing case executions), using WordPress **7.1.4**, PHP **8.2.12**, a separate temporary MariaDB database and synthetic provider responses. The HTTP preview/approval/restore workflow passed with Elementor 4.4.0, including Canvas persistence, visual reports, both stages' tokens and the scoped frontend stylesheet. Missing Elementor and versions 3.20.0/4.5.0 correctly disable writes. PHP/JavaScript syntax checks passed. Thirteen shared Blog Writer/API/media/usage files were compared by SHA-256 to 1.1.0 and are unchanged. No existing local site database or real OpenAI generation was used.

The five-section premium cafe scenario compares the same content/media references through the original compiler and the visual compiler. Its deliberately repeated media reference tests deterministic correction rather than the quality of a live model answer:

| Criterion | Original compiler | Visual compiler |
| --- | --- | --- |
| Section composition variants | One equal-column structure | Five: split, content, cards, features, CTA |
| Distinct attachments across five image slots | 1 | 5, selected by controlled metadata |
| Extra repeated image uses | 4 | 0 |
| Tablet product grid | Inherits three desktop columns | Explicit two-column setting, mobile one column |
| Local display type scale | Inherits theme/kit unless individually set | 64 / 48 / 38 px, verified in native CSS |
| Card design | Basic columns | Native padding, margin/gap, radius, shadows and optional hover |
| Solid text contrast | No deterministic check | At least 4.5:1 checked before saving |

These are structure, CSS and metadata results. Media fixtures are synthetic JPEGs with controlled metadata, not visually verified cafe photographs. The browser automation host was unavailable, so rendered screenshots, measured viewport overflow and actual photographic contrast were not reviewed. No Elementor Pro installation was available: conditional CTA/Animated Headline contracts are not a claim of tested Pro rendering. Advanced Motion Effects, Slides authoring and Atomic editing remain deferred.

Additional primary references used for 1.2: [responsive controls](https://developers.elementor.com/docs/editor-controls/responsive-control), [native box shadow group](https://developers.elementor.com/docs/editor-controls/group-control-box-shadow), [page settings/layouts](https://elementor.com/help/page-settings/), [motion effects and accessibility](https://elementor.com/help/motion-effects/), [Core/Pro capabilities](https://elementor.com/help/elementor-pro-vs-free/). The actual installed Core control definitions and emitted CSS were checked as well; documentation alone is not used to assert a native control exists.

Live OpenAI generation, site-specific themes/addons/Pro widgets, custom breakpoints, every supported-version patch and visual behavior across real browsers/devices require staging validation with the site's own configuration. They are not implied by passing mocked-provider integration tests.

### Recorded image placement validation in 1.3.6

The integration suite passed 50 cases with Elementor 4.4.0 Core and 50 with Core plus PRO Elements 4.3.2 on an isolated WordPress 7.1.5 installation with PHP 8.2.12. The OpenAI Responses and Images endpoints used controlled responses.

| Case | Verification |
| --- | --- |
| A · Five-section homepage | Five native empty Image widgets across Hero, About and Services, with no image request. The proposal and the approved page both remain drafts. |
| B · Split hero | The desktop photo column reserves its space and stacks below the copy on tablet and mobile. The native widget keeps the empty media value and responsive styling. |
| C · Service cards | Three independent image slots and responsive rows of three, two and one column at 1440, 820 and 390 px in Chrome. The preview labels appear only on the authorized review URL. |
| D · AI image mode | An authorized image request produces a Media Library attachment, and the native widget stores its attachment ID and alt text. A simulated failure leaves its Image widget empty. |
| E · Media Library reuse | Five subjects match distinct existing attachments with generation disabled. Manually selected media also survives an unavailable generated image in the same draft. |
| F · Elementor editor | The browser test opens the generated draft in Elementor, selects an existing Media Library image, saves and reloads the editor, and checks the rendered draft. |

The integration suite also exercised editable alternatives for Image Box, Call to Action, Slides and galleries. The Blog Writer and SEO Optimizer regression suites covered local metadata, Rank Math and Yoast configurations. Live OpenAI generation and browser coverage outside the recorded configuration remain pending.

### Recorded Create Page validation in 1.3.4

The disposable WordPress 7.1.5 installation passed 47 integration cases and the HTTP preview suite with PHP 8.2.12, Elementor 4.4.0 and PRO Elements 4.3.2. A job queued by 1.3.1 resumed after the update and produced an editable draft. Separate cases covered a removed Image widget, a failed image request, repeated grids, kit colors and alternative text.

The real estate brief used Elegant and the bicycle workshop used Bold through Automatic. Chrome opened both drafts at 1440, 820 and 390 px and verified column order, image loading and responsive text. The tests followed local anchors and the published contact destination and checked the native button hover. The Elementor editor saved and reloaded a Heading and container padding on both pages. The fixture used controlled OpenAI responses and synthetic images. Live model generation and photographic quality remain pending.

### Recorded Create Page validation in 1.3.1

All 43 integration cases passed on WordPress 7.1.5, PHP 8.2.12 and Elementor 4.4.0 with PRO Elements 4.3.2. The HTTP suite verified the real frontend preview, the required review step and draft approval. Tests exercised kit references, missing photos and editorial information, the Sol access message and model-specific reasoning.

Chrome preview checks covered the About and Services drafts at 1440, 820 and 390 px. They verified one visible H1, responsive columns, CTA navigation, gradient visibility and reduced motion. Editor checks saved and reloaded a native Heading and container padding in each draft.

The Terra and Sol requests used the same fixture, assets and Medium reasoning. The same synthetic token counts returned estimated costs of $0.001091 and $0.002181, respectively. Actual model latency and output quality require a live project key.

### Recorded 1.3 compatibility validation

| Elementor Core | Additional provider | Integration cases | Generation-ready contracts |
| --- | --- | --- | --- |
| 3.21.5 | None | 38/38 passed | 14 Core |
| 3.30.0 | None | 38/38 passed | 14 Core |
| 4.4.0 | None | 38/38 passed | 14 Core |
| 3.30.0 | PRO Elements 3.29.0 | 38/38 passed | 20 |
| 4.4.0 | PRO Elements 4.3.2 | 38/38 passed | 20 |

The 190 case executions used WordPress 7.1.4/PHP 8.2.12 and the explicitly disposable database. Existing local PRO Elements copies were tested without changing their code or the source sites. Provider versions were activated in separate PHP requests and their normal database migrations initialized in the test installation. Tests expect unavailable advanced widgets in Core-only cases; native rendering of all six advanced adapters is exercised in both provider configurations, in both classic and Flexbox layouts.

Additional coverage includes native repeater field compatibility, responsive Advanced Gallery, Counter motion-free output, Slides media retention/fallback, actual native Form_Record validation blocking unconfigured forms, ordinary-form isolation, composite-widget/style preservation through approval and exact restore, and provider changes invalidating a reviewed preview. `tests/widget-capabilities.php` separately proves a registered CTA can be authored without any official Pro constant and rejects incompatible control/repeater fields and Atomic classes. The real HTTP suite passed with Core 4.4.0 + PRO Elements 4.3.2, checking the inventory API/admin markup alongside existing preview, Canvas, nonce, approval and restoration behavior.

PHP/JavaScript syntax checks and SHA-256 comparisons of the thirteen shared Blog Writer/API/media/usage files passed. Provider plugins are not bundled in the ZIP, and no real site database, OpenAI billing or form email delivery was used. Vendor MCP deprecation notices in the disposable installation are outside this module; Cort AI Studio does not enable or invoke that integration.

Limits remain explicit: the Core eligibility range is 3.21–4.4; individual native controls may vary and trigger alternatives; unrelated registered widget IDs need adapters; Basic Gallery's tablet columns follow native/theme behavior; form actions/integrations and composite content editing require Elementor. Official Elementor Pro was not separately tested. Live OpenAI choice of the expanded schema and browser/device visual QA remain separate staging checks. Atomic generation/editing/conversion is excluded.

Primary references: the provider's own [PRO Elements feature description](https://proelements.org/) and Elementor's [classic widget data/control structure](https://developers.elementor.com/docs/data-structure/widget-element). Native local PHP definitions and actual document save/render results, rather than product names, determined these contracts.
