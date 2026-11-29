# TODO — pjax seamless navigation (Aghimuan)

Plan: `.kilo/plans/1795927612339-pjax-seamless-navigation.md`
Status: DONE + DEPLOYED (2026-11-29). All 11 in-scope pages refactored, validated, deployed live, and verified (SHA256 MATCH). Nav-highlight + doubled-URL fixes deployed in a second pass.

## Established pattern (apply to every remaining page)

1. Add `<script src="/js/pjax.js" defer></script>` right after `<script src="/js/member-list.js?v=2" defer></script>`.
2. Tag every page inline `<style>` with `data-pjax-style` (`<style data-pjax-style>`).
3. Wrap page content: `<div id="pjax-root">` immediately inside `<div class="app-main">`, closing `</div>` right after `</main>` (footer stays OUTSIDE the root, so it persists).
4. Tag each page inline `<script>` with `data-pjax-script`.
5. Make page scripts swap-safe:
   - Wrap non-IIFE scripts in `(function(){ 'use strict'; ... })();`.
   - Expose any function used by inline `onclick=` on `window` (e.g. `window.openLightbox`).
   - Guard listeners bound to persistent chrome (membersBtn, lightbox, document, window) so they bind once:
     - membersBtn: `if (btn.dataset.pjaxBound === '1') return; btn.dataset.pjaxBound = '1';`
     - lightbox / document / window: `if (!window.__xxxBound) { window.__xxxBound = true; ... }` and share mutable state on `window` when the handler needs fresh per-run state.
6. Validate: `node "C:\Users\ADMINI~1\AppData\Local\Temp\kilo\check-inline.js" "<file>"` (0 errors) and `node --check www\js\pjax.js`.

## Done

- [x] `www/js/pjax.js` — router created (GET + same-origin only, no-store, AbortController, DOMParser + importNode/replaceChild, re-execs `script[data-pjax-script]`, swaps `style[data-pjax-style]`, title/history/scroll/focus/aria-live, popstate, full-load fallback on error). `node --check` passes.
- [x] `www/index.html` — pjax-root around main; 2 styles tagged; 4 scripts tagged; script 3 wrapped in IIFE; lightbox state moved to `window.__aghiLightboxState` + bind-once guard; `window.openLightbox` exposed; membersBtn guarded; pjax.js included. Inline check: 0 errors.
- [x] `www/about.html` — done (IIFE, membersBtn guard, pjax-root, style tag, include). 0 errors.
- [x] `www/faq.html` — done. 0 errors.
- [x] `www/404.html` — done. 0 errors.
- [x] `www/creation.html` — done (IIFE, `window.openLightbox`, lightbox bind-once guard `window.__aghiCreationLightboxBound`). 0 errors.
- [x] `www/resources/index.html` — done. Script was already an IIFE; converted `document` click + `window` keydown to shared handlers (`window.__aghiResClick` / `window.__aghiResKeydown`) with bind-once guards; membersBtn guarded. 0 errors.
- [x] `www/resources/suggest.html` — done. pjax.js include, style tag, pjax-root, `data-pjax-script` on inline script AND on `cover-cropper.js` (idempotent IIFE, safe to re-run), membersBtn guard. 0 errors.
- [x] `www/creations/index.html` — done. Removed duplicate `<main id="main">`; pjax-root; style tag; script tagged (already IIFE); converted persistent `#hubModal`/`#lightbox`/`window` handlers to shared handlers (`window.__aghiCreHubClick`/`__aghiCreHubKey`/`__aghiCreLbClick`/`__aghiCreKeydown`) with bind-once guards; membersBtn guarded. 0 errors.
- [x] `www/creations/submit.html` — done. Module (firebase) + inline scripts tagged; pjax-root; style tag; converted document keydown/click/selectionchange to shared handlers (`window.__aghiSubKeydown`/`__aghiSubClick`/`__aghiSubSel`); membersBtn guarded. 0 errors.
- [x] `www/games/index.html` — done. Script wrapped in IIFE; pjax-root; style tag; membersBtn guarded; `data-no-pjax` added to all game1-4.html links. 0 errors.
- [x] `www/profile.html` — done (was missed in first pass). Module + inline scripts tagged; pjax-root; style tag; inline script wrapped in IIFE; membersBtn guarded. 0 errors (PHP stripped for check).

## Remaining (code)

- [ ] None. All 11 in-scope pages done.

## Then

- [x] Local HTTP smoke test (partial): dev server on :8080 returns 200 for index/about/faq/404/creation/resources-index/creations-index/games-index, each contains `id="pjax-root"`; `/js/pjax.js` served 200. Tag-balance check passes on all 11 pages.
- [ ] Interactive click-through (needs a browser): chrome persists, back/forward, no duplicate widgets, excluded pages (admin/library/reviewers/login/signup/feedback) full-load, forms POST normally, reduced-motion.
- [ ] Update `AGENTS.md` / session log in `.claude/PRPs/plans/aghimuan-ui-ux-performance-overhaul.plan.md` per workflow.
- [x] Deployed to live server (owner said go). 13 files uploaded, all SHA256 MATCH; live 200.
- [x] Post-deploy fixes (deployed + verified): active top-nav/tab/drawer highlight now synced by the router after each swap; nav links made root-relative (fixes `/resources/resources/index.html` doubling); sliding cyan glow on the active item (reduced-motion aware); cache-bust `styles.css?v=12`, `pjax.js?v=2`.

## Notes / gotchas

- Bash tool has no `grep`; use the grep/read tools.
- Local PHP CLI lacks `pdo_sqlite`, so `profile.html`, `resources/suggest.html`, `creations/submit.html` fatal locally (live-only) — can't runtime-test those locally.
- `creations/index.html` and `games/index.html` already link `styles.css?v=11` + `/css/ui.css` (styles.css is duplicated there; harmless, left as-is).
- Do NOT touch other authors' uncommitted changes; make surgical edits only.