# Changelog

All notable changes to Smart Image Matcher are documented here.

Format: [Keep a Changelog](https://keepachangelog.com/en/1.0.0/)
Versioning: [Semantic Versioning](https://semver.org/spec/v2.0.0.html)
=================================================================================


## [3.7.14] - 24/12/2026

### Fixed

- **Numbers in filenames were dropped (issue 8).** `scoreSlugMatch()` took any trailing number and any `NxN` off both names, so `smith-wesson-model-29.jpg` matched "model 10" and `how-to-score-an-elk-5x5.jpg` matched "6x6". Only a single copy digit (`photo-2`, `photo-scaled-1`) comes off now, and only for an exact match; sizes come off filenames only, from three digits up; names that differ in a number are held. The blocked-images list still blocks every copy.
- **One-word headings inserted anything (issue 9).** "Diet" in an article about red foxes scored 100 for `grizzly-bear-diet.jpg`. `RelevanceGuard::isCertain()` now allows an insert under a heading with fewer than two topic words only when the image is about nothing else or shares the article's own topic; otherwise it goes to Review. Headings with no topic at all ("Texas", "Laws") drop such images. Applies to AI picks too.
- **Phrases matched inside longer words (issue 10).** "Black Bear" was found in `black-bearded-dragon.jpg`. Filename, title and alt phrases are compared word by word.
- **Irregular plurals (issue 11).** `stemWord()` returned wolves, geese and mice unchanged and made doves "dof". They now become their singular. Schema version 10 rebuilds the image index in the background.
- **List headings from 10 on (issue 12).** The number in "12. Red Fox" counted as a word to match. It is left out of matching; heading hashes do not change. "22 Long Rifle" keeps its number.
- **An article could take the image named for another (issue 13).** `red-fox-den-facts` took `red-fox.jpg` when it ran before `red-fox`. `FeaturedImageService::hasAnothersExactName()` now holds it for Review in runs, on upload and in scheduled matching. The featured image checker shows the reason.

## [3.7.13] - 11/11/2026

### Changed

- **Model numbers were treated as years.** `FeaturedImageService::withoutYears()` removed any 19xx or 20xx number, so `best-1911-pistols` and `winchester-1873-review` lost their model number and could match `best-pistols` or `winchester-review`. Only 20xx counts as a year now, with an optional season end (`2026-27`, `2025-2026`).
- **Bare seasons at the end count.** A consecutive season with no four-digit year (`pheasant-hunting-season-in-pennsylvania-26-27`) is removed like `2026-27`. Only at the end of the name and only when the second number is the next year, so `gifts-for-kids-11-12` and `best-10-20-gauge-shells` keep their numbers.
- The same rule is used by the Bulk Media Uploader duplicate check and by Telema's keyword and auto-link matching, so all three agree on what one keyword across seasons is.

## [3.7.12] - 05/11/2026

### Fixed

- **Trashed articles kept images locked.** `FeaturedImageService::ownerPostIds()` counted any post whose `_thumbnail_id` was the image, including trashed ones (`…__trashed`), so `deer-hunting-season-in-minnesota.jpg` (exact match) was refused for the new "Deer Season in Minnesota 2026-27" because the deleted old article still used it — the cause of most "No good match" results in the deer series. Only live articles (publish, draft, pending, future, private) own an image now; the filename side already ignored trashed posts.

## [3.7.11] - 05/11/2026

### Added

- **"Why didn't an article get its featured image?"** (Bulk Processor → Tools). Enter a post ID, link or slug; `GET /featured-explain` (`ReviewToolsController::featuredExplain()`, `FeaturedImageService::explainForPost()`) returns the article's real slug, whether it has a real / placeholder / no featured image and whether it is ignored, the six closest image names with score and method, and for each the rule that stops it (blocked, rejected for this article, another article's featured image — with that article's title and slug — or not an exact / prefix match), plus a verdict. Read-only.

## [3.7.10] - 05/11/2026

### Fixed

- **Exact filename matches were ignored when AI matching was on.** `ArticleProcessor::processFeatured()` let the AI featured gate replace the slug score entirely, so a failed or unsure AI call left an exact match such as `deer-hunting-season-in-kentucky.jpg` for "Deer Hunting Season in Kentucky 2026-27" unassigned ("No good match" on 113 of 114 articles in a featured-only run). The slug check now always runs first; an exact or prefix match at or above the auto-insert threshold decides on its own, and the AI is asked only when there is none (fewer AI calls too).
- **The Run progress froze after one failed status check** ("About 12 min left" for 30+ minutes while the run carried on). `bulk.js` keeps polling through errors (up to 40 in a row), says "Cannot reach the server — still trying" after three, and shows "No progress for N min" when the done count has not moved for five minutes instead of an old estimate.

## [3.7.9] - 05/11/2026

### Fixed

- **Yearly articles did not get their image** (e.g. `deer-hunting-season-in-kentucky.jpg` for "Deer Hunting Season in Kentucky 2026-27"). Since 3.7.8 an image used by last season's article counted as "another article's image" and was refused, and a filename carrying last season's years (`…-2025-26`) never matched this season's slug. New `FeaturedImageService::withoutYears()` drops year and season tokens (`2026`, `2026-27`, `2025-2026`; never other numbers, and only when at least two words remain). `scoreSlugMatch()` compares slugs without them, so `…-kentucky-2026-27` and `…-kentucky-2025-26` are an exact match; `ownerPostIds()` treats articles that differ only by year as one series, not another article.

## [3.7.8] - 31/10/2026

### Fixed

- **Another article's image was inserted under a heading** (e.g. `Dangerous-Dog-Breeds-Banned-in-New-Hampshire.jpg` under "Is my breed banned in New Hampshire?" in "Aggressive Dog Laws in New Hampshire"). Keyword matching only compared heading and filename words, so an image made for one article could fill another. New `FeaturedImageService::ownerPostIds()`: an image belongs to another article when it is that article's stored featured image (site-wide placeholders excluded) or its filename is an exact / prefix slug match for that article (`isAutoAssignSafePair()`, checked in both directions via `postsMatchingImageSlug()`). `ArticleProcessor::processHeadings()` sets such an image aside and takes the next best (up to five tries); it is never inserted and never sent to Review. `processFeatured()` never offers another article's featured image.
- Migration 9 re-runs the pending re-check once; `PendingRecheck` now also rejects waiting suggestions that use another article's image (featured slot: only its actual featured image). `MatchRepository::pendingBatchAfter()` returns `heading_hash`.

## [3.7.7] - 26/10/2026

### Fixed

- **The featured image stayed in the article body too.** Body inserts already skip the post's current featured image (`InsertionService::withoutFeaturedImage()`), but nothing covered the opposite order: an image placed under a heading earlier and later picked as the featured image (exact slug match in an article run, a Review approval, upload-time / scheduled auto-assign, AI generation or fal recovery) was left in the body. New `FeaturedImageService::setFeaturedImage()` sets the thumbnail and removes standalone copies of that image from the body in one save (gallery images stay). `ArticleProcessor`, `FeaturedImageService::assignFeaturedImage()`, `JobRunner` (Review approvals, AI generation done) and `AiImageGenerator` now use it instead of `set_post_thumbnail()`. In an article run the emptied heading is matched again in the same pass, never with the featured image.

## [3.7.6] - 23/10/2026

### Fixed

- **Posts holding a placeholder featured image were skipped by "Missing featured image" runs.** The candidate query only selected posts with no `_thumbnail_id` (or 0), so a post whose stored featured image was the KSM Extensions fallback (saved by its "Save the fallback image into posts" option) never reached the per-post placeholder check in `hasActionableFeaturedImage()`, and its matching image was never set. New `FeaturedImageService::missingFeaturedMetaQuery()` also matches the known placeholder IDs (`sim_known_placeholder_featured_attachment_ids`). It replaces the five separate "missing" meta queries in `FeaturedImageService`, `FeaturedImageController`, `BulkController`, `FiaaCron` and `FalRecoverBatch`.

## [3.7.5] - 17/10/2026

### Fixed

- **Removed images could come back.** Only images with a plugin insert record were remembered, and those records are pruned after 90 days. Every library image the remover takes out is now stored on the article (post meta `_smart_image_matcher_removed_images`, `BodyImageRemover::removedImageIds()`), and `ArticleProcessor::processHeadings()` never inserts those images into that article again — hourly runs, "Process article on first publish" and Bulk Processor runs alike.
- **Inline images were not removed.** In block content only `core/image` blocks were removed; an image inside a paragraph, Classic (`core/freeform`) or Custom HTML block was skipped and not counted in the preview. `InsertionService::withoutImages()` now edits those blocks' markup (`stripImagesFromHtml()`), drops a paragraph or HTML block left empty, and `standaloneImageIds()` counts them. Layout blocks (media-text, cover) and gallery images are never edited.
- Uninstall also removes the per-article ignored / removed-images / relevance-count meta.

## [3.7.4] - 17/10/2026

### Added

- **Remove images from body…** in the Posts list bulk actions (admins). It never removes anything by itself: it opens Bulk Processor → Tools → Remove images from articles with the selection filled in and previewed (`POST /body-images/preview`). Choose every image in the body or only images this plugin added, optionally ignore the articles, then remove in groups of 25 (`POST /body-images/remove`). The featured image is never touched and gallery images are left alone; one save per article (WordPress keeps a revision). A removed image the plugin had inserted becomes `rejected` for its heading, so runs do not put it back. `Domain\BodyImageRemover`; `InsertionService::removeImages()`, `withoutImages()`, `standaloneImageIds()`; `MatchRepository::insertedBodyRows()`, `setStatusByIds()`, `deleteByIds()`.

### Fixed

- **Insert approved could insert images twice.** Inserted images kept the `approved` status, so Insert approved re-queued every post that ever had one, and the insert path did not check for images already in place. `InsertionService::performBulkInsert()` now skips images already in the post and headings that already have an image (`smart_image_matcher_already_inserted`). Inserted rows get a new `inserted` status (`MatchRepository::STATUS_INSERTED`, set by `markInserted()` and by `runBulkInsertJob()` once the image is in the post), so the Review dock's approved count is right. Migration 8 runs a one-time background reconcile (`JobRunner::runReconcileApproved()`, hook `smart_image_matcher_queue_reconcile_approved`) that marks old approved rows whose image is already in the post. Daily cleanup prunes `inserted` rows after 90 days like `approved`.
- **Approved featured suggestions were never applied.** Insert approved sent them to heading insertion, which found no heading. `runBulkInsertJob()` now sets the featured image when the post has no real one (and drops the approval when another featured image was set meanwhile).

## [3.7.3] - 17/10/2026

### Fixed

- **An article's own featured image could be inserted under its first heading.** Before 3.6.2 a fallback featured image (KSM Extensions) made posts look like they already had one, so runs skipped the featured slot while the heading pass matched the article-title image to the first heading. `ArticleProcessor::processHeadings()` now keeps the featured candidate (the featured slot's pick from this run, or `scoreBestForPost()` when that slot did not run, e.g. headings-only) out of the body whenever the post has no real featured image and the candidate scores at or above the Review floor.

### Added

- **Featured images stuck in the article body** (Bulk Processor → Tools): scan posts by type and status in batches of 100 (`GET /featured-misplaced`), preview each article with the body image, then move the ticked ones (`POST /featured-misplaced/move`, 25 per request). A post qualifies only when it has no real featured image, is not ignored, and its body holds an exact or prefix filename match (`FeaturedImageService::isAutoAssignSafeAttachment()`). Moving sets the featured image, then removes the image from the body in one save. `FeaturedImages\MisplacedFeaturedImages`; `InsertionService::removeImage()` / `withoutImage()` (blocks: drops `core/image` blocks with that ID and their innerContent placeholders, never inside a gallery; Classic: caption, figure, image-only paragraph, bare image).

## [3.7.2] - 16/10/2026

### Fixed

- Admin notices from other plugins landed inside the Dashboard and Bulk Processor header (WordPress inserts them after the first `h1`), splitting the title from its description. Both views now print `<hr class="wp-header-end">` after the header.
- Dashboard: the 24 h / 48 h toggle stacked vertically (`.sim-dash-card-head > div` made it a one-column grid); KPI "Runs →" links no longer wrap.
- Bulk Processor: mode-card descriptions floated away from their titles (`align-content: start`); "What to fill" wrapped onto a broken second row in a narrow card and now stacks (container query on `.sim-bp-card`); spacing around the summary button and the Loading text.
- The health strip rendered only after `/schedule` returned and pushed the page down; it now shows "Checking automatic runs…" immediately.
- The article count no longer blinks to "…" on every change; the last number stays dimmed until the new one arrives.
- Schedule shows post type names ("Posts") instead of slugs.

### Changed

- Bulk Processor matches the approved demo more closely: the bulk bar appears only once an article is selected; Draft and Scheduled are pre-ticked (Published never is); More filters says Show / Hide; the summary rail shows an estimated time from the last finished run's pace; Review's summary line shows candidates hidden by relevance rules; featured suggestions are titled "Featured image" in normal text.

## [3.7.1] - 16/10/2026

### Added

- **Ignore article on Missing Images.** Each article row has "Ignore article" with Undo. New `POST /missing-images/ignore-article` (`MissingImagesController::ignoreArticle()`, free tier) uses `IgnoredArticles::set()`; un-ignoring re-indexes the post. Ignored articles stay out of Missing Images, Review and every run until un-ignored (Undo, or Bulk Processor → Tools → Ignored articles).

## [3.7.0] - 16/10/2026

### Added

- **Bulk Processor redesign** (`admin/views/bulk-processor.php`, `admin/js/src/bulk.js`, `admin/css/sim-bulk.css`), built from `docs/html-demos/bulk-processor-redesign.html`. Four tabs: Run | Review | Schedule | Tools, plus a health strip that says whether automatic runs are working.
  - **Run:** step-by-step form (mode → which articles → options) with a summary rail that shows the live article count (`POST /jobs` with `dry_run`), the score bands, and the button labelled with the count. Status chips (Draft ticked, Published never pre-ticked), featured-image segmented control, "More filters" disclosure (IDs/slugs, taxonomy, content, published/modified dates, stop after). What to fill is a segmented control; Replace featured images hides for headings-only runs; image style only appears for Generate. Saved selections can be deleted. Progress shows Inserted / To review / No good match / Had an image, an ETA, and errors.
  - **Review:** one row per article with a score-distribution bar, status, and "N hidden by rules". Per article: Approve ≥ auto (only the suggestions shown), Reject all, Ignore article — each with Undo. Bulk bar for selected articles. Filters: search (title, heading or post ID), slot, score band, source. Each suggestion shows the shared topic words, flags one-word matches, and shows the featured reason. ✓ approves; ✕ rejects **for that heading only** and is remembered. "Block site-wide…" sits behind ⋯ with a confirmation that lists what it affects (`GET /review/block-impact`); it has no keyboard shortcut. Keys: A approve, R reject here, J/K move. Sticky dock with approved/rejected tallies and Insert approved.
  - **Schedule:** automatic-run settings, open runs with **Close stuck job** and **Re-queue lost**, and every logged tick including skips.
  - **Tools:** Fix incorrect featured images, Recover fal.ai images, **Blocked images** (unblock) and **Ignored articles** (un-ignore).
- **Remembered Reject.** A rejected image is never suggested again for that heading (or that featured slot): `MatchRepository::rejectedImageIds()`, used by `ArticleProcessor`. Rejected rows are kept 365 days (was 30) because they are that memory.
- **Ignore article.** `Domain\IgnoredArticles` (post meta `_smart_image_matcher_ignored`). Ignored articles are skipped by `ArticleProcessor`, Bulk Processor selections, the scheduled run and the Missing Images index; ignoring removes their waiting suggestions.
- `RelevanceGuard::sharedTopicTerms()` and a per-article count of candidates dropped by the relevance rules (`_smart_image_matcher_filtered`).
- REST: `POST /review/decide` (approve / reject / reset a list of suggestions — only pending rows can be decided and only decided rows reset), `POST /review/reject-article`, `POST /review/ignore`, `GET /review/ignored`, `GET /review/blocked`, `POST /review/unblock`, `GET /review/block-impact`, `GET /schedule`, `POST /jobs/{id}/close`, `POST /jobs/{id}/requeue-lost` (`REST\ReviewToolsController`). `GET /review` gains `search` and `band` and returns `total_suggestions` and `approved_waiting`; `POST /review/approve-article` accepts `min_score`. `Sanitizer::removeExcludedImageSlug()`.
- **Dashboard redesign** (`admin/views/dashboard.php`, `admin/js/src/dashboard.js`, `admin/css/sim-dashboard.css`, `Admin\DashboardData`), built from `docs/html-demos/dashboard-redesign.html`: health strip; KPIs for images inserted today vs yesterday, Review backlog (with one-word matches), current run with ETA, and featured coverage; **Runs by hour** chart over 24/48 h (inserted and sent to Review per hour, hatched skipped ticks, a band over stalls, tooltip, table view); recent runs with result bars and stop reasons; Queue card (waiting / overdue / running, the article running now, pace, last finished, watchdog, Check now); Automation and "How images are chosen" cards; **Needs your attention** (lost articles with Re-queue, one-word matches, a large backlog) with Dismiss; **Errors grouped by message** with count, time range, affected posts, details, Dismiss and Clear all (`REST\DashboardController`, `Logger::removeErrors()`). The error log keeps 50 entries (was 20); the tick log keeps 96 (was 12).

### Fixed

- Featured coverage could show more than 100% when a post had more than one `_thumbnail_id` row; posts are now counted once (`COUNT(DISTINCT)`), with scheduled, pending and private posts included.
- Queue health said "Blocked" (red) whenever actions were 30+ minutes overdue, even while the queue was working through a backlog. If actions finished in the last 10 minutes it now says "Busy" (amber) instead; red is kept for a queue that is not moving.
- `GET /review` with "Last run" used the wrong placeholder value once other filters were added.

### Changed

- Bulk Processor and Dashboard strings are translated with `wp.i18n` (`wp_set_script_translations()`) instead of a localized string array.

## [3.6.2] - 16/10/2026

### Added

- Featured Review cards explain why the suggestion was not assigned: `FeaturedImageService::explainSlugMatch()` (auto-assignable?, shared words, words only in the article slug, words only in the filename) and `BulkController::featuredReason()`, returned as `reason` on featured rows from `GET /review` and shown under the filename.

### Fixed

- **Featured Review suggestions were invisible on sites with a fallback featured image.** `BulkController::pendingRowAlreadyHasImage()` used `has_post_thumbnail()`, which a fallback plugin (KSM Extensions `default_post_metadata`) makes true for every post, so every featured row was dropped by `omitInsertedHeadings()` — a run could report 256 sent to Review while Review said "Nothing to review". It now uses `FeaturedImageService::hasActionableFeaturedImage()`, the same saved-and-real rule runs use. Existing pending rows reappear. Same fix in `AiImageGenerator` (a finished fal.ai featured image was never set while a fallback was active). The 3.5.2 featured-in-body guards (`ArticleProcessor`, `InsertionService`, Missing Images library) use `getStoredThumbnailId()` instead of `get_post_thumbnail_id()`.
- The Run tab "In progress" pill stayed on after a run finished while the Review tab was open; polling now updates it on any tab.
- Run tiles: "No good match" reads "articles still without a featured image" for featured-only runs (was "headings still without an image"); the Review button counts suggestions, not articles.

### Changed

- Published is never chosen for the user. Bulk Processor Run and the Fix incorrect featured images tool no longer pre-tick Published (Draft stays ticked). `POST /jobs` with no status now returns `smart_image_matcher_no_status` (400) instead of falling back to Published + Draft — an empty list would also make WP_Query default to Published. Empty-status fallbacks are Draft in `PostStatuses::sanitizeList()`, `Sanitizer::postStatusList()`, `FiaaCron::getPostStatuses()`, `bulk.js` and `generate-images.js`; the `fiaa_cron_post_statuses` default is `draft`; `FeaturedImageService::run()` without statuses (`wp sim fiaa`) uses draft, pending and scheduled. Saved settings are unchanged. Removed "(Publish recommended)" from the fal.ai recovery help text.

## [3.6.1] - 16/10/2026

### Added

- **What to fill** for article runs: `both` (default, unchanged behaviour), `featured` (featured image only — `processHeadings()` never runs, so the body is never touched) or `headings`. `ArticleProcessor::normalizeFill()`; `fill` param on `POST /jobs`, stored in job config and passed by `JobRunner::runArticleProcessJob()`. New `fiaa_cron_fill` setting (Settings → Scheduled Run → What to fill) applied by `FiaaCron`. Run labels gain "· featured image only" / "· headings only".

### Changed

- Run counts: a heading that already has an image is now `has_image`, not `skipped`. `skipped` means no good match. Bulk progress tiles: Inserted · Sent to Review · No good match · Already had an image (Generated shown in the No good match tile when non-zero). Outcome line adds "Already had an image N".

### Removed

- Dead Featured Images page code (page removed in 3.3): `admin/views/featured-images.php`, `admin/views/partials/featured-ai-generate.php`, `admin/js/src/featured-images.js`, `Settings::renderFeaturedImagesPage()`, `Plugin::featuredAiGenerateI18n()` and its enqueue block.

### Fixed

- The legacy `smart-image-matcher-generate-images` redirect pointed at the removed Featured Images page; it now opens Bulk Processor → Run in Generate featured mode with `post_ids` prefilled.

## [3.6.0] - 16/10/2026

### Added

- **Missing Images page** (`Admin\MissingImagesPage`, `admin/views/missing-images.php`, `admin/js/src/missing-images.js`, `admin/css/sim-missing.css`): headings with no image under them, grouped by article. Filters: numbered only, no images at all, status, post type, category, search (title / content / post ID), sort by most missing or newest. Copy formats: search phrases, headings as written, grouped by article — per article, for selected articles (kept across pages), or for everything matching (`/missing-images/all`, capped at 2,000 articles). Per heading: copy phrase or heading, Google Images / Unsplash / Pexels links, library search (RelevanceGuard-filtered, never the featured image or one already in the article) with insert via the existing `/posts/{id}/insert`, and "Not needed".
- `Domain\MissingImagesIndex`: per-post index in post meta (`_smart_image_matcher_missing*`) using the same heading extraction, hierarchy filter and "already has an image" rule as article runs. Search phrase = heading without numbering, brackets or filename-unsafe characters, plus the article's US state when the heading has none. Updated on `save_post` (including after SIM inserts) and built for existing posts by a batched Action Scheduler scan (`smart_image_matcher_queue_missing_scan`, 100 posts per batch, resumable). DB version 7 starts the scan.
- `REST\MissingImagesController`: `GET /missing-images`, `GET /missing-images/all`, `GET /missing-images/library`, `POST /missing-images/ignore`, `POST /missing-images/rescan`.
- `RelevanceGuard::placesIn()`.

### Fixed

- `uninstall.php` now unschedules the review re-check job added in 3.4.9.

## [3.5.2] - 12/10/2026

### Fixed

- The featured image could be inserted under a heading in the same article. `ArticleProcessor` excluded images already in the body but not `_thumbnail_id`, and the featured slot is filled first, so the first heading often got the same file. The featured image now counts as used when heading images are chosen, and `InsertionService::bulkInsert()` drops any row that would put the post's featured image in its body (`InsertionService::withoutFeaturedImage()`), covering Review approvals, the editor matcher and Abilities. A request containing only the featured image returns `smart_image_matcher_featured_in_body`.

## [3.5.1] - 02/10/2026

### Fixed

- AI calls were made with AI matching switched off. `match_mode` (Settings → Matching → Default Match Mode) was only read by the settings page; `ArticleHeadingAiGate`, `ArticleFeaturedAiGate`, `MatchController::resolveMode()` and the editor `aiMatching` flag all used `ProviderBridge::isAvailable()` alone, so a connected OpenRouter provider meant AI ranking on every article run since 3.4.0. New `ProviderBridge::isAiMatchingEnabled()` requires Match Mode = AI **and** a connected provider, and reads the setting first so Keyword mode never probes the provider. `resolveMode()` also honours an explicit keyword request.

## [3.5.0] - 24/09/2026

### Fixed

- Hourly runs stopped for 31 hours (22 Sep 23:02 → 24 Sep 06:00). One article action of a scheduled run was killed without reporting back, so the run stayed `processing`, and `FiaaCron`'s overlap guard skipped every tick until the daily cleanup failed it after 24 h. Killed article actions are now counted (`JobRunner::recordLostArticle()` from `action_scheduler_failed_action` / `action_scheduler_unexpected_shutdown`), and a run with no progress for 45 min and nothing left in the queue is closed.
- The whole queue stalled for 15+ hours behind one action stuck `in-progress` ("Maximum simultaneous queues already in progress"). New `Queue\QueueWatchdog` runs on WP-Cron — not Action Scheduler, so it runs while the slot is held — and calls Action Scheduler's own `QueueCleaner::mark_failures()` / `reset_timeouts()` (15 min) when an action is stuck or a claim is stale.
- A closed run no longer flips back to `processing` when a late article reports in.

### Added

- Provider HTTP requests made by SIM text calls are capped at 60 s (`ProviderBridge::TEXT_TIMEOUT`).
- Every scheduled tick is recorded with its outcome (ran / skipped and why / nothing to do); the last 12 appear on the Dashboard.
- Dashboard → Queue Health: status badge from live data, last hourly run, next run, waiting / overdue / running counts for the plugin's Action Scheduler group, what is blocking the queue, watchdog activity, and a **Check now** button (`admin-post.php?action=smart_image_matcher_watchdog_now`).
- Every plugin action failure (timeout, fatal, exception) is logged to Dashboard → Recent errors with hook, post and reason.

## [3.4.9] - 23/09/2026

### Fixed

- Review suggested images for the wrong state (22 of 176 rows on one Review page: Idaho → `Right-to-Farm-Laws-in-Virginia`, Hawaii → `…-in-Colorado`). New `Domain\RelevanceGuard` rejects any image naming a US state that the heading and article title do not. Multi-word states are matched first, so West Virginia ≠ Virginia.
- Review suggested images sharing only the state name (another 22 of 176: “Property Tax … in Kansas” → `Bowfishing-laws-in-Kansas`). With places and generic legal words removed, heading and image must share at least one word.
- Stale Review rows survived re-processing when a heading’s outcome changed to skip or generate. They are now cleared.

### Changed

- The guard runs on the candidate shortlist before keyword scoring or AI ranking (headings and featured), so rejected images never reach the model. Place and generic lists are filterable: `sim_relevance_place_terms`, `sim_relevance_generic_terms`.
- DB version 6: existing pending rows are re-checked once by a batched Action Scheduler job (`smart_image_matcher_queue_pending_recheck`, 200 rows per batch); failing rows are marked rejected.

## [3.4.8] - 19/09/2026

### Fixed

- Wrong images inserted for state and plural headings. The image index stored raw words (`massachusetts`, `rules`) while headings looked up stemmed words (`massachusett`, `rule`), so correctly spelled filenames never made the shortlist and typo’d or singular filenames won instead. Index and lookup now share one normalisation, and the index rebuilds once in the background after updating (DB version 5).
- Pronouns and question words (`you`, `your`, `own`, `how`, `what`…) no longer count as matches. “Can You Hunt on Your Own Property…” no longer pulls in `can-you-butcher-your-own-animals-…`.

### Changed

- Featured auto-assign is exact / prefix slug only again, on every path (slug scoring and AI ranking). Anything weaker is parked in Review instead of being set on the post.
- An AI-ranked heading image only auto-inserts when its filename, title, or alt also covers the heading’s keywords (keyword score at or above the Confidence Threshold). Otherwise it goes to Review.

## [3.4.7] - 11/09/2026

### Fixed

- Insert no longer fatals with `Class "SmartImageMatcher\Cache\Cache" not found`. `.gitignore` had `cache/`, which ignored `src/Cache/` so those classes never shipped in the GitHub zip.
- Tools → AI Request Logs no longer labels SIM ranking as Anthropic with no model. Availability used `is_supported_for_text_generation()`, which ignores `using_provider()` and hits every connector’s `/models` endpoint. OpenRouter is now checked on its own registry entry.
- OpenRouter requests from SIM send `X-Title: Smart Image Matcher` and `HTTP-Referer` so the OpenRouter App column is not Unknown.

## [3.4.6] - 11/09/2026

### Fixed

- Text ranking now actually pins OpenRouter. `method_exists( $builder, 'using_provider' )` is always false on WordPress’s magic prompt builder, so the declared pin never ran and the Client used Anthropic or DeepSeek instead.

## [3.4.5] - 11/09/2026

### Fixed

- Insert Image no longer surfaces WordPress's generic "critical error" HTML. Nested heading inserts keep block `innerContent` in sync so `serialize_blocks()` does not fatal. Crashes are caught; the modal shows the real error and the last 20 errors are stored on Smart Image Matcher → Dashboard (debug.log is not required).

## [3.4.4] - 10/09/2026

### Fixed

- The in-content matcher no longer sends headings that already have a following image to the AI (or keyword matching). Those headings are skipped, same as Process articles.

## [3.4.3] - 06/09/2026

### Changed

- Excluded Image Filenames block featured-image auto-assign only. Those files can still be inserted next to headings.
- The exclusion list keeps the filename plus extension (`types-of-sparrows.jpg`) instead of a bare slug.
- Process articles and Insert all skip an image that is already in the same article, and pick the next match instead of inserting it twice.
- Excluded Image Filenames is an add/remove list with a fixed-height scroller, not a growing textarea.

## [3.4.2] - 04/09/2026

### Changed

- Settings → AI Features keeps one card. Matching (OpenRouter text), Generation (fal.ai), Vision, and Alt text are labeled groups inside it.

## [3.4.1] - 04/09/2026

### Changed

- When a text provider is connected, the article featured-image slot uses the AI score. Title, slug, and focus keyword only build the candidate shortlist. AI failure or an empty ranking no longer slug-assigns a false friend (post “Foxes” will not take `eastern-fox-squirrel.jpg`). Extra article words such as diet or habitat still allow a clean subject file (`american-goldfinch-winter-diet` may use `american-goldfinch.jpg`). Upload-time FIAA stays slug-only so uploads are not blocked on an API call.

## [3.4.0] - 04/09/2026

### Changed

- When a text provider is connected, article heading match and auto-insert use the AI score. Keywords only build the candidate shortlist. AI failure or an empty ranking no longer falls back to a keyword 100% insert (so “Foxes” will not auto-insert `eastern-fox-squirrel.jpg`).
- The post-edit matcher and the “insert best match for selected heading” command use the same AI path: opening the matcher queues AI ranking (does not run on editor load). No keyword fallback while AI is active. A failed queue returns an error instead of a keyword 100% list.

### Added

- Settings → AI Features: **Preferred text model** (`mistralai/mistral-nemo`) and **Backup text model** (`meta-llama/llama-3.1-8b-instruct`). With [AI Provider for OpenRouter](https://wordpress.org/plugins/ai-provider-for-openrouter/) installed, text calls pin provider `openrouter` and pass those slugs via `using_model_preference()`.

## [3.3.5] - 01/09/2026

### Removed

- Gutenberg Post sidebar no longer has a Smart Image Matcher panel. Use the header pin (same control) to open the matcher.

## [3.3.4] - 01/09/2026

### Added

- Posts list row actions include **Generate** (next to Edit / Quick Edit) so a single post can get a featured image without selecting it and using the bulk actions dropdown.

## [3.3.3] - 31/08/2026

### Fixed

- Review hid headings that already have an image in the article (including leftover editor-carousel candidates at 100%). Auto-insert now marks the heading inserted and deletes other pending rows for that heading.
- Featured slug matching treats WordPress copies (`-2`, `-scaled-1`) as the original filename so a primary-keyword file still scores 100% (previously 88%, below auto-insert). The attachment file basename is indexed when it differs from `post_name`. Short species files still lose to that exact slug; keep them on Excluded Image Filenames when they prefix a longer URL.
- Admin menu icon is the original landscape silhouette again. The photo+check tile stays in `assets/icon.svg` for GitHub / wp.org only; using it in the menu made the SIM item blank.

## [3.3.2] - 31/08/2026

### Added

- Review rows show the image filename (or attachment slug) after the heading. The same name appears in the image modal.
- Excluded Image Filenames accept a full media URL (the filename is used). The same blocklist now applies to in-article heading matches, not only featured-image auto-assign. Matching is case-insensitive.
- Review: Never use on a slot adds that file to Excluded Image Filenames and rejects other open review slots that use it.

## [3.3.1] - 31/08/2026

### Added

- Review: click a thumbnail to open a larger image modal (Previous / Next / Approve / Reject). Approve all pending slots on one article, or Approve all pending in the current Review filter.
- Plugin icon: photo frame + check (admin menu SVG, plus `assets/icon.svg` for GitHub / plugin updates).

### Changed

- Review cards show the first 10 headings, with a Show more control for the rest.

### Fixed

- Review Approve / Reject now show Approved or Rejected on the row (green / red), with Undo. Neither action writes post content; Insert approved still does that. The image modal stays on the same heading after a decision instead of jumping away.

## [3.3.0] - 31/08/2026

### Added

- Article processor: one Action Scheduler job per post inserts strong library matches, parks the middle band for Review, and generates only in the skip band when on-demand generation is on.
- Bulk Processor is now a persistent Run | Review desk (no numbered wizard). Review is grouped by article. Operators see run labels like “Today 09:14 · 40 articles · Inserted 28 · Review 7”, never a queue hash. Review filters All pending vs Last run.
- Generate-featured Run confirms the count first (N missing featured images). Style, overwrite-featured, fal.ai recovery, and unsafe-featured cleanup live on Bulk (Run / Review) instead of the removed Featured Images page.
- Posts list bulk actions: Process articles… and Generate featured images… open Bulk Processor with the selection prefilled (admins). Editors without `manage_options` still get the list-screen generate modal.

### Changed

- SIM admin menu is Dashboard, Bulk Processor, and Settings only. Featured Images and Review Queue pages are removed (no URL redirects). Dashboard CTAs go to Bulk Run / Review. Last run tile opens Bulk Run.
- Scheduled automation and first-publish now enqueue the article processor instead of featured-only matching.
- Generate missing featured images is a Run mode with a hard confirm modal. Manual Bulk runs enqueue `HOOK_PROCESS_ARTICLE` (cancel unschedules those actions; deactivate clears them too).
- Running a selection collapses filters behind Change selection.

## [3.2.31] - 31/08/2026

### Added

- Auto-insert threshold (%) on Settings → Matching. Scores at or above this value will insert without review once article processing ships. Review floor remains the existing confidence threshold.

## [3.2.30] - 31/08/2026

### Fixed

- Bulk Processor review thumbnails were broken because `<img src>` pointed at `/wp-json/wp/v2/media/{id}` (JSON, not an image). The matches API now returns a real attachment preview URL.

## [3.2.29] - 11/08/2026

### Fixed

- Recovery was reporting wrong “already has featured” nearest posts for color listicles (`35 Different Foods That Are Green`, etc.) because color-only focus keywords scored 100% against any green/yellow plant prompt. Color/listicle fluff is no longer a valid subject token.
- Recovery candidate matching now respects the Featured Images **Post Status** checkboxes (defaults to `publish` if none selected), so drafts/private posts can be excluded.

## [3.2.28] - 11/08/2026

### Added

- Recovery preview unmatched rows include an explicit `reason` / `reason_code`: matching post already has a featured image, best match claimed by another image this batch, nearest open post below the score threshold, or no safe subject overlap. The Status column shows that text instead of a bare “Not matched” label.

## [3.2.27] - 11/08/2026

### Fixed

- Fal recovery queued context without `focus_keyword`, so sideloaded media used the full post title for filename/title/alt. Recovery now loads Rank Math / Yoast / SEOPress / TSF focus keywords (same as normal AI generate), including a finalize-time fallback if context omitted it.

## [3.2.26] - 10/08/2026

### Fixed

- Fal recovery background jobs failed for every match: `recoverFalJob()` required `current_user_can( 'edit_post' )`, but Action Scheduler runs with no logged-in user. Capability is now enforced only when a user is present (queue-time auth already happened).
- Recovery matching still under-matched because title tokens kept `why`/`my` and `leaves`≠`leaf`, and `yellow`≠`yellowing`. Matching now strips question fluff, aligns light morphology, and requires a subject/core token hit so symptom-only overlap cannot assign the wrong plant. Failed recovery rows show the server error message.

## [3.2.25] - 10/08/2026

### Fixed

- Recovery matching was under-matching (~12/100) because long SEO titles (`Causes`, `Fixes`, `Prevention`, …) diluted token overlap below 60%. Those boilerplate tokens are stripped before scoring. Focus/target keywords (Rank Math / Yoast / SEOPress / TSF) were already included via `max(title, focus)` and remain so; unmatched preview rows now include `score` + nearest title for debugging.

## [3.2.24] - 10/08/2026

### Fixed

- Recovery Preview no longer dies with a WordPress “critical error” on large libraries: fal history payloads are slimmed to prompt + image URL, candidate posts are limited to missing featured images, matching is pre-tokenized, and fatals return a REST error instead of an HTML crash page.

## [3.2.23] - 10/08/2026

### Added

- Featured Images now includes a complete orphan-recovery UI: choose a fal history window, preview safe post matches, confirm once, and monitor background recovery progress.
- One Action Scheduler job is queued per matched image, avoiding browser/REST timeouts during large recoveries.

### Changed

- Recovery candidate loading now batches posts and post meta efficiently.
- Unmatched fal images remain untouched; the UI never imports them automatically.

## [3.2.22] - 10/08/2026

### Added

- Automatic orphan recovery can query recent successful fal request history, including input/output payloads, then match generated images to posts missing featured images—no CSV or manual request IDs required.
- Recovery records fal request/model IDs on imported attachments so retries cannot duplicate media.
- Unit coverage for fal payload extraction and prompt-to-post recovery matching.

### Changed

- Async fal submit/poll is enabled by default again after queue lifecycle unit tests and a live fal-history → WordPress Media Library → featured-image recovery smoke test passed. Durable handles and request-history fallback prevent paid completions from being orphaned.

## [3.2.21] - 10/08/2026

### Fixed

- **Async fal submit/poll is OFF by default** (`sim_ai_image_use_async_queue` filter). 3.2.18–3.2.20 could mark jobs failed (5‑minute deadline / wiped tracking) after fal had already billed and finished the image, leaving orphans on fal with nothing in WordPress. Generation again waits in one Action Scheduler worker until fal completes.
- Poll path (if re-enabled): 30‑minute deadline, durable `_sim_fal_pending_*` post meta, keep fal handles on failure, retry on transient HTTP errors.
- Recovery: `wp sim fal-recover --all` or `--post_id=… --request_id=… --model_id=…`, plus REST `POST /generate-images/recover`.

## [3.2.20] - 10/08/2026

### Fixed

- Sticky progress dock can resume from the server (Action Scheduler) when the modal was closed before 3.2.19 / with no sessionStorage — hard-refresh the posts list and the dock appears for still-running featured jobs.

## [3.2.19] - 09/08/2026

### Improved

- After dismissing the posts-list featured AI modal, a sticky progress dock stays on screen with per-post status (queued / generating / done / failed), remaining count, Edit links, and “Open dialog”. Progress also resumes after list pagination via sessionStorage.

## [3.2.18] - 09/08/2026

### Added

- Server-side “already queued” guard for AI image generation (status + pending Action Scheduler start/poll actions) so a second Generate cannot double-charge fal.
- Submit/poll pipeline: start jobs build the brief and submit to fal, then short poll jobs finish sideload — large batches can run many fal jobs in parallel. Requires **AI Provider for fal.ai 1.1.8+** (`FalQueueClient`); older fal falls back to the previous blocking generate path.
- Upgrade-safe job runner: pending pre-3.2.18 AS actions (full payload in args) still complete; in-flight PHP workers finish with the code loaded for that request.

### Improved

- Modal generate status polling waits up to ~5 minutes (was ~60s) to match fal queue times.

## [3.2.17] - 07/08/2026

### Fixed

- AI image URL sideload no longer keeps fal’s CDN filename (which included size suffixes like `-2048x1152`). Files are named from the keyword/title, same as the binary sideload path.

## [3.2.16] - 07/08/2026

### Improved

- Featured Seedream 16:9 generations target **2048×1152** via the fal provider (cheap pixel-area tier). SIM stores output width/height and a Seedream cost-tier *hint* on the attachment (real $ still comes from the fal dashboard — API responses do not include price).

## [3.2.15] - 05/08/2026

### Improved

- Featured AI images force **16:9 landscape** via WP AI Client (`as_output_media_aspect_ratio`), mapped by the fal provider to Seedream `image_size` / Nano Banana `aspect_ratio`. Under-heading Generate keeps the model default. Soft landscape cue also appended to featured prompts.

## [3.2.14] - 05/08/2026

### Fixed

- Featured AI Generate button no longer looks primary/clickable while disabled; Scan is the primary action until a scan finds work, then Generate becomes primary.
- Posts-list featured AI modal no longer reopens the same batch when paging the list (strip one-shot query args from pagination; remember dismissed/queued batches in sessionStorage).

## [3.2.13] - 05/08/2026

### Fixed

- AI-generated (and WP AI featured) attachments now get `post_author` set to the parent post’s author when background jobs run with no logged-in user.

## [3.2.12] - 05/08/2026

### Improved

- AI image prompts: richer ~160-word post/section context, category/tag topic hints, stronger visual-brief instructions (subject/setting/lighting/composition), featured vs heading framing, and photo/illustration quality suffixes (no text/watermark/logo) before fal generation.

## [3.2.11] - 05/08/2026

### Changed

- Bulk featured AI estimate sits under the toolbar as a normal description (`N to generate. …`), not a bold mid-panel timer line.
- Featured Images scan card labels the wait as “Typical wait” instead of “Estimated duration”.
- Edit links in featured AI scan tables open in a new tab (`target="_blank"` + `rel="noopener noreferrer"`).

## [3.2.10] - 05/08/2026

### Changed

- Generation time estimates no longer multiply images × 60 seconds. UI now says time varies by model (often a few minutes each).

## [3.2.9] - 05/08/2026

### Fixed

- Featured/heading AI generation failed with `Bad Request (400) - temperature is deprecated for this model` during the visual-brief text step. `ProviderBridge::generateText()` and vision scoring no longer send `temperature` by default (optional override still available).

## [3.2.8] - 05/08/2026

### Fixed

- Posts-list featured AI modal showed the literal string `%d featured image job(s) queued…` because JS `sprintf` only handled `%1$d`-style placeholders; plain `%d` is now substituted.
- Modal never treated successful jobs as finished (JobRunner status is `done`, poll only looked for `completed`), so progress stalled or falsely showed “Completed 2 of 2” while images were not applied in the UI.
- Progress total no longer shrinks mid-run; per-post status updates to Queued / Generating / Featured image set / Failed; final notice tells you to refresh the list.
- Duplicate “Photo (realistic)” label in the bulk modal toolbar (broken screen-reader-only label).

## [3.2.7] - 05/08/2026

### Fixed

- Featured AI bulk scan treated **KSM Extensions** (and similar) placeholder/filter featured images as real thumbnails. Scan now uses stored `_thumbnail_id` via `get_metadata_raw()` and ignores known global fallback attachment IDs, so posts with only a placeholder can queue AI featured generation.

## [3.2.6] - 05/08/2026

### Fixed

- Posts list bulk **Generate featured images** modal failed scan with “Missing parameter(s): post_type”; bulk modal now sends `post_type` and the REST route treats it as optional when explicit `post_ids` are provided.

## [3.2.5] - 05/08/2026

### Fixed

- Gutenberg **Smart Image Matcher** icon alignment in the post sidebar panel header and editor toolbar (24px slot, centered).

## [3.2.4] - 05/08/2026

### Fixed

- Post editor **Smart Image Matcher** modal failed to load (`cfg is not defined` in `modal.js`); restored read from localized `smartImageMatcherData.aiImageStyle`.
- Gutenberg plugin React warning: missing `key` props on `SimPlugin` children.

## [3.2.3] - 05/08/2026

### Added

- **Save prompt as media Description** setting (off by default): when disabled, AI visual briefs are stored only in private attachment meta, not the media library Description field.

### Changed

- **Featured Images** is now the single admin home: **Match Runner** (slug/filename) + **AI Generate Featured Images** card (missing thumbnails only).
- Removed the separate **Generate Featured Images** submenu; old URLs redirect to Featured Images.
- Posts list **Generate featured images…** bulk action stays on `edit.php` with a **dismissable modal**; Action Scheduler jobs keep running after dismiss.
- Featured scan API returns a `skipped` list with reason codes (`already_has_featured`, etc.) so bulk UIs explain why posts were not queued.

## [3.2.2] - 05/08/2026

### Changed

- **Generate Featured Images** admin page and posts-list bulk action now queue **one featured image per post** (posts missing a thumbnail only). In-content heading images stay manual in the post editor modal (Generate / Generate All) — no need to disable on-demand generation to avoid bulk heading spam.

## [3.2.1] - 05/08/2026

### Fixed

- Restored missing `use SmartImageMatcher\Abilities\Registry as AbilitiesRegistry` in `Plugin.php` (fatal on `plugins_loaded` after 3.2.0 edits).

## [3.2.0] - 05/08/2026

### Added - Image generation shared foundations

- **Preferred image style** setting (`photo` / `illustration`) for on-demand generation, bulk runs, and auto-publish featured images.
- **Vision verification** toggle in Settings (off by default): after generation, scores the image against the focus keyword or heading; failures stay pending for modal review with `_sim_generated_vision_failed` meta instead of auto-approving.
- **GenerationRejectionStore** (`sim_ai_generation_rejections` option): blocks re-generation for rejected `(post, heading_hash, keyword, style)` combos; Regenerate bypasses via `force`.
- **Auto-generate featured image on publish** toggle: on first publish without a featured image, tries FIAA slug match then queues one featured AI image via Action Scheduler.
- `JobRunner` sets the post thumbnail when a queued job completes with `heading_hash` `featured`.

### Added - Generate Images admin page + posts bulk action

- **Generate Images** submenu (SIM → Generate Images): filter by post type/status, scan for headings with weak or no keyword matches, show image count + duration estimate, hard-confirm **Generate All**, then poll per-job status via existing `generate-image/status`.
- REST: `POST /generate-images/scan` (heading eligibility via Matcher + `AiImageGenerator::findGenerated`) and `POST /generate-images/enqueue` (batch Action Scheduler jobs with rejection/dedup skips).
- Posts list bulk action **Generate images…** redirects selected posts to the admin page with `post_ids` pre-filled for scan → confirm → enqueue.

### Added - Modal Generate All + Reject

- Modal **Generate All** button (eligible unmatched/weak headings only): hard-confirm with count and time estimate, then sequential queue + poll using preferred style from settings.
- **Reject** on AI-generated matches stores a rejection so future Generate / Generate All / bulk skips that combo until **Regenerate**.

## [3.1.4] - 05/08/2026

### Fixed - WordPress AI “Generate featured image” vs SIM attachment rules

- When WP AI imports a generated featured image, SIM now rewrites title/slug/filename to the focus keyword (else post title), attaches the media to the post (no longer Unattached), strips the “Generated by … Prompt:” wrapper down to the visual brief, and applies SIM alt-mode rules.
- Clarifies that WP AI only sets `featured_media` in the editor draft — the fal editor guard now also saves the post when generation completes so closing the tab does not lose the featured image.

## [3.1.3] - 04/08/2026

### Fixed - Image generation model pinning and sideload from fal results

- Pin image generation to the `fal-ai` provider and SIM’s preferred model list via `using_provider( 'fal-ai' )` + `using_model_preference()`, so the Client no longer falls back to Flux Schnell when preferences miss.
- Use `generate_image_result()` and accept both remote URLs and inline base64 when sideloading into the Media Library (fixes empty/failed import when the File DTO has no remote URL).

## [3.1.2] - 04/08/2026

### Added - Preferred image model in SIM settings

- Added **Preferred image model** (Seedream 5.0 Pro default, plus GPT Image 2, Nano Banana Pro, Nano Banana 2). Connectors still hold API keys only; SIM chooses the model via `using_model_preference()` against that closed list — no open-ended “first suitable” pick.
- Generate / image readiness now probes image-capable models separately from text providers (PromptBuilder still needs a text connector).

## [3.1.1] - 04/08/2026

### Added - On-demand AI image generation in the modal

- When keyword matches are missing or weak (confidence under 40%), the modal can queue an AI image for that heading via Settings → Connectors (image-capable provider required).
- Generation runs in Action Scheduler: visual brief + optional subject gate inside the job, then sideload to the media library with `_sim_generated*` meta, alt mode (`keyword` / `descriptive`), and an “AI Generated” badge with Regenerate.
- New REST routes: `POST …/posts/{id}/generate-image` and `GET …/generate-image/status` (section text re-extracted server-side by heading hash).
- Settings: On-demand image generation, Subject gate, Generated image alt text.
- Featured-image AI fallback (`AiFeaturedImage`) now uses the shared `AiImageGenerator`.

## [3.1.0] - 30/07/2026

### Fixed - Media library index backfill on large libraries

- Replaced the unchunked `ImageRepository::backfillAll()` loop (which paginated the entire media library inside a single Action Scheduler execution) with a resumable `backfillBatch()` that processes one page per execution and persists a cursor. On libraries of 5,000+ images the old loop could exceed PHP's `max_execution_time` / Action Scheduler's async-request watchdog and be killed partway through, permanently leaving the rest of the library unindexed and therefore invisible to the matcher even though the images existed and were searchable in Media Library.
- `JobRunner::runIndexBackfill()` now runs one batch and self-enqueues the next instead of looping internally.
- Added `Queue::maybeResumeIndexBackfill()`, called on every request via `Migrator::maybeRun()`, which re-enqueues an incomplete backfill that has no pending/in-progress action — self-healing after a killed or abandoned run with no manual intervention required.
- Added `wp sim reindex` (`--fresh`, `--batch-size`) for manually resuming or restarting the backfill outside of Action Scheduler.

### Fixed - Scheduled Featured Image Auto-Assigner reliability

- `FiaaCron::runScheduledAssignment()` no longer calls `FeaturedImageService::run()` synchronously inside a single Action Scheduler execution (which scored every candidate post against the entire attachment slug map in one PHP process and could fail outright on large sites). It now collects candidate post IDs and queues a batched job through the same resumable pipeline (`Queue::enqueueFiaaRun()` / `JobRunner::runFiaaRunJob()`) the manual "Run Matcher" button already used safely.
- Added an overlap guard so a new scheduled tick is skipped while a previous scheduled run is still queued or processing, instead of starting a second concurrent pass over the same posts.
- The "Last Scheduled Run" summary on the Featured Images admin page is now written when the batched job completes (`JobRunner::finalizeScheduledFiaaRun()`), preserving the same fields the old synchronous run used to report.

### Fixed - Orphaned Action Scheduler hooks after the sim_* rename

- Actions still scheduled under the pre-rename `sim_*` hook names (e.g. `sim_queue_index_backfill`, `sim_fiaa_scheduled_run`) failed forever with "no callbacks registered" since nothing listens for those names anymore. Added a one-time migration (`Migrator::migration4ClearLegacyActionHooks()`) plus cleanup on deactivation and uninstall to cancel them.

### Added - More frequent scheduled run intervals

- Added `every_4_hours`, `every_6_hours`, and `every_8_hours` options alongside hourly/twice-daily/daily for the Featured Image Auto-Assigner's scheduled run. Safe to use on large libraries now that each run is a bounded, resumable batch rather than a single synchronous pass.

## [3.0.9] - 22/07/2026

### Added - FIAA excluded image filenames

- Added an **Excluded Image Filenames** setting (Settings + Featured Images page) so specific images can be blocked from featured-image auto-assign.
- Accepts filenames or slugs (`fly-fishing` or `fly-fishing.jpg`), one per line (commas also accepted).
- Excluded images are skipped on upload, Match Runner, and scheduled runs.
- Existing featured images that use an excluded filename are flagged as unsafe by **Fix Incorrect Featured Images** (method: `excluded`) so they can be cleared without changing matching rules for other short stems.

## [3.0.8] - 21/07/2026

### Fixed - Post editor FOUC

- Stopped the Classic Editor "Smart Image Matcher" trigger from flashing at the top-left while the block editor loads.
- The classic trigger markup is no longer rendered on block-editor screens; Gutenberg continues to use the sidebar/document panel.
- On Classic Editor screens the button is mounted below the title field before it is shown.

### Added - GitHub → WordPress updates

- Restored automatic updates from the public GitHub repo via [Plugin Update Checker](https://github.com/YahnisElsts/plugin-update-checker).
- Releases are published by GitHub Actions when a semver tag is pushed (`3.0.8` — leading `v` optional, not required).
- Release zips attach as `smart-image-matcher.zip` and use the matching `CHANGELOG.md` section as the public release notes.
- GitHub updates can be disabled for wp.org builds with `SMART_IMAGE_MATCHER_DISABLE_GITHUB_UPDATES` or the `smart_image_matcher_enable_github_updates` filter.

## [3.0.7] - 27/06/2026

### Fixed - Featured Images notice placement

- Audit scan and cleanup notices now render inside the **Fix Incorrect Featured Images** card instead of the Match Runner card.

## [3.0.6] - 27/06/2026

### Fixed - Featured image audit scan

- Fixed **Scan for Unsafe Featured Images** failing before the REST request reached WordPress by sending scan filters as query parameters instead of a GET request body.

## [3.0.5] - 27/06/2026

### Added - Featured image audit cleanup (no CLI)

- Added **Fix Incorrect Featured Images** tools on the Featured Images admin page.
- **Scan for Unsafe Featured Images** lists posts whose current featured image would not pass today's strict auto-assign rules.
- **Clear Unsafe Featured Images** queues a background job that removes only those risky assignments (exact/prefix matches are left alone).
- Added REST endpoints: `GET /featured-image-audit` and `POST /featured-image-audit/clear`.
- Added `FeaturedImageAudit` service and `FeaturedImageService::isAutoAssignSafePair()` helper.

## [3.0.4] - 27/06/2026

### Changed - Featured image slug matching safety

- Match Runner now auto-assigns only **exact**, **prefix**, and **reverse-prefix** filename slug matches.
- Token-overlap matches (e.g. `bass-fishing-season` vs `bass-fishing-regulations`) are held for manual review instead of being assigned.
- Added distinguishing-term detection so posts and images that share state/topic words but differ on key terms are flagged as **held for review**.
- Updated Featured Images help copy and Held For Review rules to document the stricter auto-assign policy.

### Added - Tests

- Added unit tests for featured-image slug scoring, including the Rhode Island season/regulations false-positive case.

## [3.0.3] - 27/06/2026

### Added - Featured Images admin (variation 6)

- Redesigned the Featured Images page with a dual-panel layout (run controls left, coverage sidebar right).
- Added a **Save Run Settings** button so post status, featured image filter, max posts, and overwrite choices persist in `smart_image_matcher_settings`.
- Added REST endpoints to read and save manual Run Matcher settings (`/featured-image-manual-settings`).
- Manual runs now auto-save settings when **Run Matcher** is clicked.

### Changed - Post status handling

- Post Status checkboxes now list every queryable WordPress post status (including custom statuses), not a hardcoded five-item list.
- Default saved manual run statuses are `publish` and `draft`.
- Scheduled FIAA status pickers on the settings page also use the dynamic status list.

### Fixed - Featured Images form layout

- Fixed Run Matcher options using a stale 3-column grid instead of the variation-6 two-column layout.
- Normalized select and number input sizing so controls align with the prototype instead of oversized WordPress admin defaults.
- Restyled Held For Review rule rows and badges to match the variation-6 card list (stacked items, amber Hold pills, green Auto pills).

### Changed - Match Runner naming and progress UX

- Renamed the manual featured-image tool from **Run Matcher** to **Match Runner** on the Featured Images page and dashboard.
- Match Runner now shows a highlighted progress panel, percent-complete label, **Running...** button state, and auto-scroll to progress when a job starts or resumes.

## [3.0.2] - 2026-06-27

### Fixed - Featured Image Auto-Assigner scheduling

- Added scheduled-run checkbox filters for multiple post statuses and featured-image state so daily automation can target only the posts that should be checked.
- Added scheduled-run summary details for total processed, duration, statuses used, featured-image filter, and overwrite state.
- Added a next scheduled action display on the Featured Images page when Action Scheduler can report the next `smart_image_matcher_fiaa_scheduled_run`.
- Fixed the Scheduled Auto-Assignment card badge so it reflects enabled/disabled state instead of always appearing active.

### Changed - Manual Featured Image runs

- Added manual Run Matcher checkbox filters for multiple post statuses, plus featured-image state and max queued posts.
- Changed manual run defaults to target posts missing featured images instead of queueing every article and then skipping posts with thumbnails.
- Made overwrite mode explicitly switch to the full featured-image sweep behavior so existing images are only replaced intentionally.

### Changed - Admin help text

- Added plain-language guidance for daily schedule timing, background processing, overwrite behavior, skipped posts, unmatched posts, and safe matching holds.
- Clarified settings descriptions for matching, caching, upload-time assignment, scheduled post types, scheduled statuses, and scheduled featured-image filters.

## [3.0.1] - 2026-06-20

### Fixed - wp.org Plugin Directory review compliance

- Removed all premium feature gating to comply with Guideline 5 (no trialware/locked features). `Premium::has()` now always returns `true` — all features are fully enabled in the wp.org build.
- Removed all "Pro", "Upgrade", and "Premium" labels/badges from settings pages, dashboard, featured-images page, and bulk processor page.
- Removed `load_plugin_textdomain()` call (WordPress auto-loads translations for wp.org-hosted plugins since 4.6).
- Excluded `src/Premium/License.php` and `src/UI/PremiumLock.php` from the wp.org zip build (license-check and upgrade-link code).
- Updated Action Scheduler from 3.9.3 to 4.0.0.
- Added `iamkingsleyf` to the readme.txt contributors list.
- Updated readme.txt to remove the "Pro Features" section and document AI external service usage.
- See `docs/wp-org-review-fixes.md` for full details.

### Fixed - Plugin Check compliance

- Made `Migrator::migration2AddHeadingHash()` idempotent for partially migrated installs.
- Fixed activation failure when `wp_smart_image_matcher_matches.heading_text` already exists but `heading_hash` or `heading_tag` is missing.
- Added per-column and per-index existence checks before altering `wp_smart_image_matcher_matches` and `wp_smart_image_matcher_queue`.
- Ensured activation runs the inverted-index migration so `wp_smart_image_matcher_image_terms` is created immediately.
- Added direct-access guards to plugin PHP files that were flagged by Plugin Check.

### Fixed - Bulk processor

- Fixed the Bulk Processor admin page rendering as an empty shell when the page-specific script was not enqueued or failed during boot.
- Fixed Bulk Processor step content mounting into the breadcrumb instead of the panel area because breadcrumb items and panels shared `data-step` attributes.
- Renamed Bulk Processor Step 3/4 copy from "Processing" and "Review Queue" to "Find Matches" and "Review & Insert" to clarify that matching happens before any post content is changed.
- Changed cancelled Bulk Processor jobs to return to Configure with a visible cancellation notice instead of leaving the user stranded on Step 3.
- Fixed cancelled Bulk Processor jobs re-opening Step 3 after refresh by removing arbitrary recent-job auto-resume and remembering cancelled job IDs locally.
- Marked cancelled/failed/completed Bulk Processor jobs with `finished_at` when status is updated through the REST controller.
- Added durable Bulk Processor job resume behavior after page refresh/reload using the persisted current job ID.
- Added a Step 4 "Cancel Review" action and stopped completed jobs from persisting as the current job after refresh/navigation.

### Fixed - Settings

- Fixed Plugin Check errors for unescaped numeric settings output and featured-image coverage output.
- Reduced Plugin Check warnings for custom-table SQL, template-local variable naming, intentional `smart_image_matcher_` hooks, bundled Composer metadata, and non-wp.org textdomain loading.
- Reworked Abilities and WP AI Client calls so future WordPress APIs are invoked only through runtime-checked dynamic callables on older supported WordPress versions.
- Included Composer metadata in release zips when bundling the Composer `vendor` directory.
- Reworked the Settings admin page into WordPress-native visible sections with an anchored section nav instead of a single undifferentiated Settings API dump.
- Reworked the Featured Image Auto-Assigner page with coverage metrics, action header, progress card, and clearer manual-vs-scheduled boundaries.
- Tightened the Featured Images page to match the UI prototype more closely: shorter title, colored metric deltas, safety selector, recent activity panel, held-for-review panel, and stronger admin page heading treatment.
- Added a dashboard landing page with coverage metrics, queue health, and matching safety rules to match the UI prototype information architecture.
- Added a Review Queue admin screen for pending/approved/rejected match visibility.
- Reworked the Bulk Processor shell and generated step content with clearer page headers, section cards, grid controls, and flattened step-panel styling.
- Added the missing Scheduled Auto-Assignment settings section linked from the Featured Images page.
- Added settings controls for FIAA scheduled runs: enable/disable, interval, post types, and overwrite behavior.
- Updated the "Edit cron settings" button to jump directly to the scheduled auto-assignment section.
- Reschedule FIAA Action Scheduler events when the saved interval changes.
- Added missing settings fields for `minimum_image_spacing` and `cache_match_results_duration`.
- Fixed AI Vision and AI Featured Image field keys so they save to the actual settings read by premium handlers.
- Fixed uninstall/deactivation cleanup to use the consolidated `smart_image_matcher_settings.delete_on_uninstall` value and clear the new scheduled FIAA action hook.
- Updated Bulk Processor job progress in `wp_smart_image_matcher_queue` as Action Scheduler jobs run, allowing the UI to reconnect to queued, processing, completed, or cancelled jobs.
- Made queued bulk match actions skip work after the parent job is cancelled.
- Enqueue Bulk Processor assets using the actual admin page hook returned by WordPress, with a fallback hook check for custom submenu variants.
- Added a visible loading/error state to the Bulk Processor page so asset or REST boot failures are diagnosable in the UI.
- Added file-modified asset versions for Bulk Processor CSS/JS to avoid stale browser cache during local testing.
- Replaced full-table `posts_per_page => -1` bulk post lookups with bounded, paginated ID loading.
- Fixed bulk insertion so approved matches are fetched and inserted correctly instead of filtering approved rows out of a pending-only query.
- Added `MatchRepository::getApprovedForPost()` and shared status-based match retrieval.

### Fixed - Plugin Check compliance

- Resolved 6 Plugin Check errors for unprepared SQL in `FeaturedImageService::getCandidatePostIdsForImageSlug()` by replacing the unrecognised `call_user_func_array` call with `$wpdb->prepare( $query, ...$args )`.
- Resolved `PluginCheck.Security.DirectDB.UnescapedDBParameter` warnings in `ImageRepository::indexImage()` and `FeaturedImageService` by adding the sniff code to the existing PHPCS ignore/disable comments.
- Resolved `WordPress.DB.PreparedSQL.InterpolatedNotPrepared` and `WordPress.DB.DirectDatabaseQuery.NoCaching` warnings in `dashboard.php`, `review-queue.php`, and `Plugin::runDailyCleanup()` by replacing misplaced inline `phpcs:ignore` comments (which only suppress the line they sit on, not the interpolated SQL on the next line) with correct `phpcs:disable`/`phpcs:enable` blocks that include all three sniff codes.
- Resolved `Internal.LineEndings.Mixed` warnings in all five Abilities classes by normalising mixed CRLF/LF line endings to consistent LF.
- Resolved `WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound` warnings in `dashboard.php` and `review-queue.php` by prefixing template-local foreach variables with `smart_image_matcher_`.

### Fixed - wp.org Plugin Directory review compliance

- Removed all premium feature gating to comply with Guideline 5 (no trialware/locked features). `Premium::has()` now always returns `true` — all features are fully enabled in the wp.org build.
- Removed all "Pro", "Upgrade", and "Premium" labels/badges from settings pages, dashboard, featured-images page, and bulk processor page.
- Removed `load_plugin_textdomain()` call (WordPress auto-loads translations for wp.org-hosted plugins since 4.6).
- Excluded `src/Premium/License.php` and `src/UI/PremiumLock.php` from the wp.org zip build (license-check and upgrade-link code).
- Updated Action Scheduler from 3.9.3 to 4.0.0.
- Added `iamkingsleyf` to the readme.txt contributors list.
- Updated readme.txt to remove the "Pro Features" section and document AI external service usage.
- See `docs/wp-org-review-fixes.md` for full details.

### Added - Bulk post selection

- Expanded Bulk Processor post selection beyond post type plus explicit IDs.
- Added status filters for published, draft, pending, scheduled, and private posts.
- Added manual ID/slug import using comma, space, or newline-separated values.
- Added search filtering across title, content, excerpt, and slug.
- Added taxonomy filtering with `taxonomy:term-slug,term-slug` syntax for categories, tags, and custom taxonomies.
- Added published-date and modified-date filters.
- Added featured-image filters for any, missing featured image, or has featured image.
- Added content filters for posts with headings, posts with no existing images, and posts not previously processed by SIM.
- Added a max-post limit control to cap queued work.
- Added browser-local saved selections for repeatable bulk filter sets.

### Changed - Featured image matching

- Replaced exact-only featured-image slug matching with a smart slug scorer shared by upload-time assignment, manual runs, REST, and Abilities.
- Added exact, prefix, reverse-prefix, and token-overlap scoring for featured image assignment.
- Added minimum shared-term rules so generic one-word image slugs do not auto-win broad article slugs.
- Added ambiguity protection: close-scoring featured-image candidates are reported for manual review instead of being auto-assigned.
- Manual Featured Image Auto-Assigner results now show image slug, score, method, and top ambiguous candidates.
- Changed the Featured Image "Run Matcher" admin action from a blocking page submit to a queued Action Scheduler job with live progress polling.
- Added progress counts, recent activity, refresh resume, and cancellation for manual Featured Image Auto-Assigner runs.
- Delayed the activation index-backfill action so it does not immediately appear as a past-due Action Scheduler task on activation.
- Added a queued-job warning when Action Scheduler has not picked up a manual Featured Image Auto-Assigner run.
- Expanded deactivation/uninstall cleanup for SIM Action Scheduler hooks, including index backfill and manual featured-image runs.
- Locked scheduled Featured Image Auto-Assigner automation behind the Pro feature flag ahead of Freemius integration.
- Set scheduled FIAA defaults to disabled and force scheduled-run settings off when the Pro feature is inactive.

### Changed - Insertion service

- Simplified `InsertionService` construction by removing an unused `HeadingLocator` dependency.
- Updated REST, queue, ability, container, and unit-test call sites for the new constructor.

### Changed - Developer tooling

- Restored Composer dev dependencies with PHPUnit, PHPCS, PHPStan, WPCS, and WP-CLI i18n tooling.
- Fixed `tests/run-unit.ps1` so it calls the installed PHPUnit binary reliably on Windows.
- Migrated `phpunit.xml.dist` to the PHPUnit 10 schema.
- Added `tests/phpstan-bootstrap.php` for project-specific WordPress, Action Scheduler, WP-CLI, and WP AI symbols.
- Updated `phpstan.neon.dist` to use the PHPStan bootstrap.
- Fixed PHPCS text-domain property syntax in `phpcs.xml.dist`.

### Verified

- PHP syntax check passes for non-vendor, non-legacy plugin/test PHP files.
- PHPUnit passes: 41 tests, 64 assertions.
- PHPStan level 5 passes with no errors.
- Composer validation passes.
- WP-CLI activation could not be verified from this shell because the Local database named `local` was not selectable.

## [3.0.0] — 2026-06-01

### Architectural — Complete rebuild on PSR-4 foundation

- Namespace `SmartImageMatcher\`, PSR-4 autoload from `src/`, PascalCase class names (no underscores)
- Hand-rolled `spl_autoload_register` (same pattern as the canonical WP AI plugin)
- Action Scheduler bundled via Composer for reliable background processing
- Zero hardcoded API keys — AI routes through `wp_ai_client_prompt()` (WP 7.0)

### Added — Insertion Engine (Phase 2)

- `HeadingExtractor` — walks Gutenberg block tree; falls back to regex for Classic posts
- `HeadingLocator` — stable `sha1(level:normalised_text:occurrence_index)` heading hashes; no byte offsets ever
- `InsertionService` — block-tree-based; splices image blocks by hash; ONE `wp_update_post()` per bulk operation
- `BlockBuilder` — single source of truth for `core/image` blocks; no `width`/`height` on `<img>`

### Added — Performance (Phase 3)

- `wp_smart_image_matcher_image_terms` inverted index — SQL `SUM(weight)` query replaces full-library PHP iteration
- Match result cache by `(post_id, post_modified, mode)` — repeat modal opens on unchanged posts are instant
- Action Scheduler–backed AI calls — no synchronous 30-second blocks on the post-edit screen
- `ImageRepository::backfillAll()` — one-time AS job populates the index on activation

### Added — REST API (Phase 2)

- `POST /smart-image-matcher/v1/posts/<id>/match` — per-heading match results
- `POST /smart-image-matcher/v1/posts/<id>/insert` — insert single image by heading hash
- `POST /smart-image-matcher/v1/posts/<id>/insert-batch` — insert N images in one post update
- `POST /smart-image-matcher/v1/posts/<id>/featured-image` — assign featured image by slug
- `GET  /smart-image-matcher/v1/match/status` — poll AI job status

### Added — Bulk Processor (Phase 4) — Premium

- Find → Queue → Review → Insert workflow driven by Action Scheduler
- Full REST API: `POST /jobs`, `GET /jobs/<id>`, cancel, paginated review queue, per-match approve/reject/swap, `POST /jobs/<id>/insert-approved`
- `bulk.js` 4-step SPA: Select Posts → Configure → Processing (live polling) → Review Queue
- `wp sim bulk-match` WP-CLI command

### Added — WP 7.0 AI integration (Phase 5) — Premium

- `ProviderBridge` — wraps `wp_ai_client_prompt()`; zero hardcoded provider credentials
- `AI\Matcher` — 2-phase: keyword candidates → AI re-ranking; auto-fallback to keyword on any AI error
- `AI\ResultParser` — JSON-only contract; strips markdown fences; validates candidate IDs
- `Premium\AiAltText` — generate alt text on upload (when enabled) and bulk fill
- `Premium\AiVisionMatch` — blend visual content scoring (60%) with keyword scoring (40%)
- `Premium\AiFeaturedImage` — AI-generated featured images as FIAA cron fallback (when enabled)
- `gutenberg.js` — Gutenberg sidebar, document panel, two `@wordpress/abilities` registered

### Added — WordPress Abilities API (Phase 4–5)

- `smart-image-matcher/find-matches-for-post`
- `smart-image-matcher/insert-image-after-heading`
- `smart-image-matcher/score-image-against-heading`
- `smart-image-matcher/assign-featured-image-by-slug`
- `smart-image-matcher/queue-bulk-match` (premium-gated)
- Two client-side Abilities for the command palette

### Added — Settings (Phase 6)

- `smart_image_matcher_settings` single option (autoload=no) replaces 27 individual autoloaded options
- Settings API with per-field sanitizer callbacks and range clamping
- AI feature controls: alt-text on upload, vision matching, featured image generation
- Premium badge on locked fields in the free build

### Fixed (from audit)

- Stable tag mismatch (was `1.3.0`, now `3.0.0`) — audit C1
- Missing `load_plugin_textdomain` — audit C3
- Undefined `$content` variable in insert response — audit C4
- `flush_rewrite_rules()` on activation — audit W10
- Inline `onclick=` on admin-bar button — audit W8
- Capability `edit_posts` used for per-post operations — now `edit_post($id)` — audit S1/H9
- Shared nonce across all AJAX actions — now per-action — audit M6
- Orphan cron events on uninstall — audit CR11
- `wp_cache_flush()` after every insert — was already fixed in 2.5.2; confirmed gone
- `print_r($_POST)` unconditionally logged — was already fixed in 2.5.2; confirmed gone
- GUID `LIKE %pattern%` full-table scan in FIAA — removed — audit PERF6

### Removed

- Direct Anthropic API client (`class-sim-ajax.php`, `class-sim-ai.php`)
- `smart_image_matcher_claude_api_key` encryption (no secrets stored; use Settings → Connectors)
- Byte-offset `heading_position` column in `wp_smart_image_matcher_matches` (replaced by `heading_hash`)
- 27 individual autoloaded `smart_image_matcher_*` options (replaced by `smart_image_matcher_settings`)
- Placeholder Bulk Processor "Coming Soon" page

---

For history prior to 3.0.0 see `.legacy/CHANGELOG.md`.

## [3.0.0] — TBD

### Changed — Complete rebuild

- PSR-4 architecture under namespace `SmartImageMatcher\`
- Block-tree-based insertion via `Insertion\InsertionService` and `Insertion\HeadingLocator`
  — eliminates byte-offset drift (root cause of every "CRITICAL Gutenberg" release)
- REST API (`smart-image-matcher/v1/*`) replaces `admin-ajax.php` handlers
- Single `smart_image_matcher_settings` option (autoload=no) replaces 27 individual autoloaded options
- Action Scheduler for AI calls and bulk operations — no synchronous page-load blocks
- SQL inverted index (`wp_smart_image_matcher_image_terms`) replaces full-library PHP array
- Provider-agnostic AI via `wp_ai_client_prompt()` — no hardcoded Anthropic dependency
- WordPress Abilities API integration — five abilities registered
- Full Bulk Processor: find → queue → review → insert workflow
- Per-action REST nonces replacing shared `smart_image_matcher_editor_nonce`
- `current_user_can( 'edit_post', $post_id )` per-resource capability checks
- Settings page rebuilt on WordPress Settings API

### Removed
- Direct Anthropic API client (`class-sim-ai.php`)
- `smart_image_matcher_claude_api_key` encryption (no secrets stored; use Settings → Connectors)
- Byte-offset `heading_position` column (replaced by `heading_hash`)
- Admin-bar inline `onclick` JavaScript
- `flush_rewrite_rules()` on activation

### Fixed
- Undefined `$content` variable in `insert_image()` success response (audit C4)
- `edit_posts` generic capability on per-post AJAX mutations (audit S1/H9)
- Cron events not cleared on uninstall (audit CR11)
- Bulk Processor placeholder page shipped to users (audit C5)

### Added
- `src/autoload.php` — hand-rolled PSR-4 autoloader (no Composer required in production)
- `src/Plugin.php` — central bootstrap
- `src/Premium.php` — feature gate; all features default-on during development
- `.legacy/` — v2.6.x source preserved as read-only reference until v3.0.0 ships

---

For history prior to 3.0.0 see `.legacy/CHANGELOG.md`.
