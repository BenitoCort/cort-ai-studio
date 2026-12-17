=== Cort AI Studio ===
Requires at least: 6.5
Requires PHP: 8.1
Stable tag: 1.3.10

Generate editable WordPress blog drafts with OpenAI, blended writing tones, optional research and images, and usage tracking.
Create and edit native classic/Flexbox Elementor pages through reviewed draft previews, explicit approval, and operation backups. Atomic V4 authoring is not included.
Create Page combines visual planning and content in one proposal, with native responsive compositions, editable brand references and optional effects. It supports GPT-6.1 Terra and GPT-6.2 Sol.
Create Page offers five visual styles and an automatic option. It supports editorial introductions, image-led services, benefit lists, timelines, alternating steps, team profiles and contextual calls to action.
Planned image placements stay editable as native Elementor Image widgets when media is unavailable or AI image generation is off. Page Builder previews highlight unassigned widgets and report their sections.
Classic widget capability contracts support PRO Elements without requiring official Elementor Pro. The admin panel reports registered widgets, native control compatibility and limitations. Draft form actions require manual configuration.
AI SEO Optimizer reviews SEO titles, meta descriptions and selected image alternatives for existing WordPress pages and posts. It supports Rank Math, Yoast SEO and local metadata, with editable suggestions, explicit approval and backups.

== Changelog ==

= 1.3.10 =
* Add Enhanced Diversity to AI Blog Writer with a distinct visual concept for the featured image and each illustrated section.
* Use recent related image concepts from the same site and check similar directions in PHP within the existing article request.
* Keep the chosen image prompt and caption through recovery and record successful concepts on their Media Library attachments.
* Offer Standard for conventional image planning. Alt text can use the focus phrase when it describes the selected scene.

= 1.3.9 =
* Select and combine up to 14 writing tones in AI Blog Writer with accessible chips, a selection count, and a live Combined Editorial Voice summary.
* Save default writing tones in Website Content Profile and keep the existing Brand voice field. Article instructions and explicit tones take precedence.
* Blend tones within the existing article request. Resume saved tone selections and continue processing legacy jobs with a single tone.

= 1.3.8 =
* Classify and report HTTP, OpenAI, generation, WordPress and hosting failures across Blog Writer, Page Builder and SEO Optimizer.
* Resume persisted steps, retry eligible failures with backoff, and require confirmation before an ambiguous generation is sent again.
* Add admin-only Error History, copyable diagnostics and connection checks that use model metadata without generating content.
* Track measured usage and show estimated subtotals when OpenAI usage is missing.

= 1.3.7 =
* Analyze WordPress images with Responses API vision. Image Alt Text Manager defaults to GPT-6 Luna and offers GPT-6.1 Terra.
* Select or deselect filtered images, track each result in the generation queue, and retry failed images.
* Review and edit alternatives before saving them to a page placement or the Media Library. Replacing an existing alt requires approval.

== Installation ==

1. Upload the Cort AI Studio ZIP under Plugins > Add New > Upload Plugin.
2. Activate Cort AI Studio.
3. Go to Cort AI Studio > Settings, save an OpenAI API key, and select Test Connection.
4. Complete the Website Content Profile and create a draft in AI Blog Writer.

See README.md for setup, architecture, verification, and recovery details.
