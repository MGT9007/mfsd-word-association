# Word Association 4.0.0: changes (#16, with 24i)

**From:** 3.7.0 · **Spec:** `handovers/specs-2026-10-23/WEEK1_RETROFITS_16_19_CHANGES_v1_0_0.md` §1, §3 · **Built:** 7 Dec 2026

## What changed
- **Requires MFSD Content** (`Requires Plugins: mfsd-content`); admin notice when it isn't active.
- **Safeguarding required.** Without `mfsd-safeguarding` the task shows "Steve's having a quick break…" and `/save` returns 503 `safeguarding_unavailable`.
- **Answers capped at 60 characters** each (input box and server).
- **Keyword check** on each answer, after the row is saved and before the AI call: `mfsd_safeguarding_check( child, 'word_association', <word>, <answer>, [ field 'association', source_ref 'wa:<row id>:<1-3>' ] )`.
- **Steve calls** go through `mfsd_steve_query()` with a safeguarding context: per-word summary `item` (severity = highest answer hit), parent summary `parent_summary` (with the parent-visible flags).
- **Two-tab parent view** (Course Progress → `?student_id=`): "{Child}'s view" = their words and Steve's replies, read-only; Steve's "Parent view" = **one summary over every word** (Mark, 7 Dec 2026), then the parent chat. The per-word parent summaries are gone (cleared once on upgrade). The summary is cached in `parent_ai_summary` and cleared on every new word and on any new flag.
- **Withheld answers** (unreleased moderation flags) never reach a parent: "This answer is being looked at" in the child's view tab (Steve's reply to that word held back too), "(not shown)" in the parent prompt and parent chat context.
- **Student chat** now gets the child's words as context; the **parent chat** gets them with withheld answers masked.
- **Slots:** student chat, parent summary and parent chat carry `task_slug => 'word_association'`; the parent ones `audience => 'parent'`. The parent summary slot has no tokens now (the prompt is built in PHP). The summary slot stays in SteveGPT core.
- **Context section** `word_association` (24i): each prompt word → the child's words, newest first; flagged answers are never carried.
- **Removed:** the `SAVE API DEBUG` error-log line (children's data in the log); the hand-written linked-parent queries (now `MFSD_Parent_Tabs::assert_linked()`).
- **Fixed:** the child's words are escaped on the history screen, and quoted before they're used in the summary formatting patterns.

## New files
- `includes/class-wa-content.php` (pure rules), `tests/run.php`, `tests/test-content.php` (9 tests)
- `includes/mfsd-shared-helpers.php`, `includes/class-mfsd-parent-tabs.php`: copied unchanged from the Week 2 plugins

## Set-up after deploy
- **Parent summary bot:** its prompt template is no longer used (no tokens); its instructions must ask for one adult summary over all the child's words, in the `[SECTION:]` format.
- Content aware **ON** for the Summary and Student chat bots; OFF for the parent bots until #34.

## Review fixes (Claude Code, 7 Dec 2026)
- **S1:** the student chat context now masks withheld answers too (`MFSD_WA_Content::child_chat_context()`), so Steve can't repeat them. Test added (10 tests).
- **S2:** Steve's replies are escaped before the bold/italic/line-break formatting in the browser (`formatSummaryForDisplay()`), so markup in a reply never runs — on the child's screen or the parent's "{Child}'s view" tab.

## Not changed (noted in review)
- The shared parent-summary cache can keep a summary written during a save or flag until the next one (Week 2 pattern; fix with the shared-files item).
- `course_id=1` in the portal URL is hard-coded (already there; for #27).
