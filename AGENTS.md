## Objective
- Build Hyamii business/document library (done), maintain the Laravel `custom_home` marketing site, and fix POS/receipt presentation bugs (tax-inclusive subtotal display — done).

## Important Details
- Brand: Deep Teal `#002522`, Soft Amaranth `#a33b38`. Fonts Manrope (body) + Hanken Grotesk (headings).
- VPS `72.60.188.94`, SSH key `C:\Users\impat\.ssh\id_ed25519_opencode`, web root `/var/www/hyamii`. **App runs on the HOST**: php-fpm 8.3 (socket `/run/php/php8.3-fpm.sock`) fronted by **nginx** (`/etc/nginx/sites-enabled/hyamii`), Cloudflare proxies. Deploy = `git pull && php artisan optimize:clear && php artisan view:clear` on the host (this IS effective for hyamii). Never `view:cache`.
- Standing instruction from user: **"always commit and deploy"** — commit + push + deploy after every change.
- Other VPS containers (8001 `job-hunter`, 8000 uvicorn, 8080 python, 5678 n8n, 32768 agent-zero) are UNRELATED apps — not hyamii. The earlier `:8001` curl showing Google Fonts was the `job-hunter` app, a red herring; hyamii is served by host nginx on :80/:443.
- Marketing pages extend `resources/views/landing/layout.blade.php` (shell: hy- classes, preloader, nav, footer, scripts). CMS data via `landing_home_setting()` in `app/Helper/start.php`.
- PowerShell `curl` is alias → use `curl.exe`; use `NUL` (not `$null`) with `-o` to suppress body; `grep` is not a PS cmdlet.

## Work State
### Completed
- Full document library (pitch deck, one-pager, business plan, financial model, data room, ops manual, onboarding SOP, support playbook, brand guidelines, messaging, marketing plan, merchant flyer, email/sales playbooks + templates, battlecard, social strategy/calendar/36 post graphics, showcase deck) — committed/pushed/deployed.
- Fixed about-stats "0": set static fallback text to real values.
- Realistic stats (40+ restaurants, 3k+ orders/day, 6+ cities, 99% uptime) + section consistency across pages.
- Added Contactless Table Ordering System block to all 5 pages.
- Fixed empty features services grid + pricing FAQ (controllers didn't pass `$lh`; added to `landingShared()` in `HomeController.php`).
- Fixed testimonial carousel: `public/vendor/custom-home/js/slider-init.js` now multi-slide + autoplay + pagination; added `.tp-testimonial-ai-pagination` to home/features/about + brand-styled dots CSS in layout.
- **Fixed "took too long on some networks" — two root causes:**
  1. **Google Fonts render-blocking** `<link>` to `fonts.googleapis.com`/`fonts.gstatic.com` (layout.blade.php:13-15) hung for users on networks that block/slow Google. **Fix:** self-hosted Manrope + Hanken Grotesk in `public/vendor/custom-home/fonts/` (font_0..9.woff2 + `hyamii-fonts.css`, local `@font-face`); layout now loads the local stylesheet via `asset('vendor/custom-home/fonts/hyamii-fonts.css')`. Committed/pushed.
  2. **nginx was DOWN** (`systemctl is-active nginx` = failed) → Cloudflare origin fetches failed on cache misses. **Fix:** `systemctl start nginx` + `systemctl enable nginx` (survives reboots). Config valid; now listening on :80/:443; origin responds 200 in ~0.05s. Public latency dropped from 21s/timeouts to 1.3–5.6s.
- **POS tax-inclusive subtotal display (commit `aee5ef9`):** for tax-inclusive restaurants (DELICATO id=9, tax_mode=item, tax_inclusive=1) the Sub Total showed the NET amount so VAT looked "added on". **Fix (display-only):** subtotal now shows gross (`net sub_total + total_tax_amount`, e.g. FRw13,000.00) with an "(Inclusive Tax)" hint via `modules.settings.taxInclusive`; internal net convention, discount math, DB and payloads unchanged. Touched: `pos/pos.blade.php` (`posState.displaySubTotal` in init/resets/`calculateTotal`/`updateTotalsDisplay` + `updateOrderDetailTotalsFromResponse`), `pos/order_items`/`kot_items`/`order_detail` (gross render + hint), `order/print`/`print-pdf`/`print-split` (gross + hint). Verified on VPS: all 7 templates compile in the booted app; real receipt render of order #66 shows `Sub Total: (Inclusive Tax) FRw13,000.00` / `VAT (18%) FRw1,983.05`. Committed/pushed/deployed.
- **Deferred (known follow-up):** the customer-facing display screen (`livewire/customer-display.blade.php` + `app/Livewire/Pos/Pos.php` ~L2672/2706 producers + `PosAjaxController`/`app/Livewire/CustomerDisplay.php` consumer) still shows net subtotal. Its item-mode tax row uses order-level math (percent × discountedTotal), so a gross fix must add a `display_sub_total` key through both producers + consumer + view — not user-reported, not yet built.

### Active
- (none) — "took too long" diagnosed and resolved; testimonial, fonts, and nginx all fixed.

### Blocked
- (none)

## Next Move
- Optional: other admin/app layouts (`resources/views/layouts/*.blade.php`, guest/auth/app) still reference Google Fonts; fix only if those areas show the same symptom.
- Monitor hyamii.com for stability; if nginx ever stops again, investigate why (crash/reboot) — `journalctl -u nginx` on VPS.

## Relevant Files
- `resources/views/landing/layout.blade.php` (shell; font link now local; testimonial pagination CSS; scripts)
- `resources/views/landing/{custom-home,features,pricing,about,contact}.blade.php`
- `public/vendor/custom-home/fonts/hyamii-fonts.css` + `font_0..9.woff2` (new self-hosted fonts)
- `public/vendor/custom-home/js/slider-init.js` (testimonial init)
- `app/Http/Controllers/HomeController.php` (`landingShared()` includes `lh`)
- VPS: `/etc/nginx/sites-enabled/hyamii` (web server; was down, now running)
- `resources/views/pos/pos.blade.php` (+`order_items`/`kot_items`/`order_detail`) — `displaySubTotal` gross-subtotal logic
- `resources/views/order/{print,print-pdf,print-split}.blade.php` — gross subtotal + "(Inclusive Tax)" hint
- `app/Livewire/Pos/Pos.php` / `app/Livewire/CustomerDisplay.php` / `resources/views/livewire/customer-display.blade.php` — deferred customer-display gross fix

## Environment Notes (POS work)
- Local `php artisan` times out (>180s even `view:clear`) — never rely on it locally; validate Blade via standalone `BladeCompiler` (stub View Factory for `<x-*>` tags) + `token_get_all(TOKEN_PARSE)`.
- VPS `php artisan view:cache` always aborts on pre-existing `[whatsapp::layouts.master]` module-component error — use the per-template compile script instead (`/tmp/compile_check.php` pattern: boot app, `$app['blade.compiler']`, `token_get_all`).
- `restaurant()` helper needs auth: CLI verification scripts must `auth()->login(User::where('restaurant_id', N)->first())` first.
- PowerShell `>` redirection writes UTF-16 — use `cmd /c "..."` for byte-faithful file exports.
- `modules.settings.taxInclusive` = "Inclusive Tax" (the app's established wording; `modules.menu.taxInclusive` = "Tax Inclusive").
- DELICATO test data: restaurant_id=9, tax_mode=item, tax_inclusive=1; order #66: sub_total=11,016.95 (net), total_tax_amount=1,983.05, total=13,000.
