# Kế hoạch triển khai và nghiệm thu Trans

**Tác giả:** [Thạch Thần Thánh](https://t.me/xie_shi)  
**Ngày:** 17/12/2026  
**Đặc tả sản phẩm:** [Trans-Specification.md](Trans-Specification.md).

## Ưu tiên hiện tại

**Tạm dừng:** M4.3 tiếp, Bulk live Start, runner nền Bulk hàng loạt, CLI batch tick (M4.4). **Đã gỡ** menu Công cụ → Trans Bulk (`BatchAdmin`), `ModelPrices`, và logic ngân sách chết trong `BatchBudget` — nhóm nhỏ dùng Hàng đợi; Bulk UI bật lại khi mở pilot.

**M3.S · dịch lẻ + menu/footer + link điều hướng EN** — Fake + chrome runner đạt. Settings Agnes đã nối. **Bulk live vẫn khóa.**

**Vận hành worker (18/12/2026)**

- Từ thư mục multi-lang chạy `docker compose -f docker-compose.yml -f Trans/worker.compose.yml up -d trans-worker` cho stack local. Xem log bằng `docker compose -f docker-compose.yml -f Trans/worker.compose.yml logs --tail 50 trans-worker`.
- VPS có WP-CLI chạy một tiến trình `wp trans work --wait=120 --limit=5` dưới supervisor với autorestart cả khi thoát thành công. Tiến trình kiểm tra mỗi 2 giây lúc rảnh, thoát sau 120 giây chờ hoặc sau một lượt xử lý để nạp lại WordPress. Cấu hình user và đường dẫn theo site.
- Quản trị viên có thể tạm dừng nhận job mới hoặc bật lại trong Trans → Hàng đợi. Công tắc điều khiển việc nhận job của plugin. Quản lý tiến trình Docker bằng Compose. Khi mở Admin, AJAX hỗ trợ xử lý nếu job chờ chưa có runner nhận. Kiểm tra production bằng cách xếp job, đóng tab rồi xác minh log và kết quả.
- Dịch ngay từ danh sách bài, trang, UX Block và tạo footer chạy trực tiếp. Tab Chưa có bản Anh và Thử lại dùng hàng đợi.

**Hàng đợi nền (17/12/2026):** Worker: WP-Cron `trans_process_queue` + `wp trans work`. Giới hạn chờ mặc định **20** (`pending`+`retry`; `running` hiển thị riêng). Nhóm nhỏ qua `Enqueue::attempt_group` (GET_LOCK, all-or-nothing). Trang **Trans → Hàng đợi dịch**. Retry thủ công có nonce; **không** watchdog đưa `failed` lại queue. Schema v8: `requested_by`, `group_id`, bảng `trans_queue_groups`.

**Siết enqueue→claim (17/12/2026):** Lịch `trans_process_queue` căn `Jobs::has_claimable_now` / `next_claimable_at` (cùng SQL claim, gồm running hết lease). Claimable now → hẹn `time()` + `Queue::activate_worker` (spawn loopback Docker-safe); chỉ retry tương lai → hẹn `available_at`. Giữ event đã due; kéo lịch về now khi job mới sẵn sàng trong lúc còn lịch tương lai. Nhóm: activate **một lần sau unlock**. Không Worker trong request enqueue. Nudge chỉ lúc mở tab Hàng đợi (không mỗi poll). VPS: mẫu `docker/trans-worker.sh` + supervisord example (`autostart=false`). Shared hosting: WP-Cron spawn + cron hosting `wp-cron.php` nếu có; `DISABLE_WP_CRON` → CLI/cron bắt buộc. Đo latency: `tests/queue-latency-acceptance.php`. **Số đo Fake local Docker (17/12/2026):** `admin_enqueue_ms≈5.8`, `enqueue_to_claim_ms≈7.5` (claim trong cùng process sau activate; spawn HTTP tách request). Bootstrap idle: `wp eval` ≈0.29s, `wp trans work --limit=1` (queue rỗng) ≈0.40s → giữ `SLEEP_IDLE=2` trong script runner.

**Chẩn đoán chạy nền (17/12/2026):** Phân tầng UI: đã xếp hàng / đã hẹn cron / đã thử kích (`spawn_attempted_at`) / runner thức dậy (`last_runner_*`, có thể khi queue trống) / đang chạy chỉ khi job `running` sau claim. Hiện giây chờ claimable. Enqueue OK nhưng hẹn lỗi → `queued_no_schedule`. Nút **Hẹn lại worker** (nonce, chỉ lịch+spawn). Đếm failed DB thật. GET_LOCK timeout ≠ lỗi schema/quyền.

**UI Hàng đợi (17/12/2026):** Schema v9 `request_kind` (`translate`|`propose`) ghi lúc enqueue — không suy loại từ `target_id` sau `draft_created`. Cột Nguồn: tiêu đề + dòng phụ `Trang/Bài viết/UX Block · #ID`; tôn trọng quyền; nguồn xóa / hết tiêu đề (ẩn khỏi list). Batch-load post + proposal theo trang. Trạng thái: `draft_created` → “Đã tạo bản nháp”; proposal → “Đã tạo đề xuất”. Nút Mở bản Anh / Xem đề xuất / Thử lại.

**Tab Chưa có bản Anh (17/12/2026):** Mặc định mở tab liệt kê VI thiếu EN (post/page/blocks), lọc loại + tìm tiêu đề (ID tùy chọn), chọn nhiều trang, sticky “Xếp vào hàng đợi” qua `Enqueue::attempt_group` (luôn tạo nháp). Loại mục đã có EN draft/publish/…, job pending/retry/running, và job lỗi (retry chỉ từ tab Hàng đợi). Sau xếp: ở lại list, thông báo + link Xem hàng đợi. Tab Hàng đợi giữ lịch sử, chẩn đoán WP-Cron, giới hạn chỗ.

**Pilot nghiệm thu staging (17/12/2026):** Fake runners m1/m2/m3/m3s/chrome/canonical/queue/m4/api/api02 + `single-translate-acceptance` + `_pilot-acceptance-extra` đạt. Agnes live smoke: page `2032→2033` job `#447` `draft_created` http=1. Guest publish tạm: hreflang vi↔en, canonical đúng, SEO tay trên EN; hoàn nguyên draft → Rank Math redirect `/` (không lộ nháp). Bulk live vẫn khóa. Baseline 936/937 thiếu; 578/579 trên staging là `nav_menu_item` (không phải Fake pair).

**Không quản lý token/chi phí trong Trans (17/12/2026):** Gỡ UI giá model, budget cap, spent/reserved, dự toán token/tiền. Bulk HTTP **không** reserve/đối soát ngân sách; `start_gate` không còn `budget_required` / `price_*` / `live_budget_lock` — live khóa bằng `live_start_lock` (nghiệm thu provider). Cột/bảng ngân sách cũ giữ để nâng cấp. Dry-run/Review chỉ đếm mục xếp hàng / bỏ qua + lý do. Giữ giới hạn hàng chờ, concurrency, retry HTTP (429/timeout/quota), không tự retry job `failed`.

**JSON mode (17/12/2026):** Chỉ khi `base_url` host = `apihub.agnes-ai.com` **và** model = `agnes-3.0-flash`, request dịch segment gửi `response_format: {"type":"json_object"}`. Probe kết nối **không** gắn field này. Provider/model khác giữ payload cũ. Không tự retry bỏ `response_format`. Không triển khai `json_schema`. Cache segment giữ nguyên (prompt + kiểm tra ID/placeholder không đổi).

| Hạng mục | Yêu cầu |
|---|---|
| Nội dung | Dịch tiêu đề, mô tả ngắn, nội dung, heading, CTA, chữ shortcode Flatsome đã hỗ trợ. Giữ layout/ảnh/HTML/script/cấu trúc. |
| UX Block | Dùng lại bản Anh nếu có; không thì dịch lồng đúng quyền. Lỗi → `_trans_unsupported` + UI “thiếu UX Block Anh”. |
| Menu | Admin **Tạo menu tiếng Anh**; gán Polylang `nav_menus`; fallback remap khi EN trống; không sửa menu VI. |
| Link EN | Class `EnNav` dùng chung; frontend ẩn leaf thiếu EN; parent thiếu URL giữ submenu; **Làm mới đích link** tách dịch nhãn; **Kiểm tra link tiếng Anh** trong Trans Menu & Footer. |
| Footer | Theme Options UX Block → **Tạo footer tiếng Anh**; `/en/` chỉ dùng block Anh đã publish; rewrite href/shortcode trong footer EN; nháp giữ footer VI. |
| Dịch lại | Proposal M3; bản mới `draft`; SEO tay không trong payload. |
| SEO | Không dịch Rank Math; fingerprint chỉ nội dung. |
| Admin enqueue | Chỉ xếp hàng + link tới job; cron/CLI xử lý. Nested UX Block: `run_job` đúng job + `requested_by` (bypass limit). |
| Baseline | Không đụng `97`, `334`, `578↔579`, `936→937` (staging hiện thiếu 578/579/936/937 — ghi nhận ngoài phạm vi menu). |

### Nghiệm thu hàng đợi nền (17/12/2026)

| Hạng mục | Giá trị / kết quả |
|---|---|
| Giới hạn chờ | **20** (cấu hình được trên trang Hàng đợi; đếm `pending`+`retry`) |
| Bulk live | **Khóa** — nhóm nhỏ không đi vòng BatchDispatch Start live |
| Auto-retry giữ nguyên | HTTP tạm thời trong `ChatClient` (429/5xx); `Jobs::defer_retry` khi batch pause; claim hết lease → claim lại. **Không** tự mở lại job `failed` |
| Thử lại thủ công | Nonce + quyền + giới hạn chỗ; double-click → job mở hiện tại |
| UX Block / cron | `requested_by` trên job; Worker `wp_set_current_user` + `BatchDispatch::push_context`; nested `bypass_limit` |
| Hosting ít traffic | VPS: `wp trans work --limit=5`. Hosting không CLI: cron gọi `wp-cron.php` nếu hỗ trợ. Hướng dẫn ngay trên trang Hàng đợi. |
| Chẩn đoán | Schedule fail, cron quá giờ, DISABLE_WP_CRON+CLI, retry chưa tới giờ, lease hết, DB lỗi — `queue-runner` Fake trên WP/MariaDB local. |
| Regression Fake | `queue-runner` + m1 (và m2/m3 khi cần) = 0 failures trên Docker local. **Đã kiểm tra:** WP+MariaDB local (Fake). **Chỉ hướng dẫn cấu hình (chưa smoke hosting thật):** DISABLE_WP_CRON + system cron / shared hosting không WP-CLI. |

### Nghiệm thu M3.S (17/12/2026)

**Sửa review**

| Lỗi | Cách xử lý |
|---|---|
| Relations ghi block vào `_trans_unsupported`, UI đọc glossary | Class `Warnings`: tách glossary / block_missing / unsupported; PostAction + review box đọc `Warnings::read` |
| `Worker::run()` quét hàng đợi sau nút Admin | Chỉ `run_job($job_id)`; block phụ thuộc vẫn chạy trong `Relations::ensure_block_translation` |
| Acceptance Fake/Live lẫn | Bắt buộc `TRANS_ACCEPTANCE_MODE=fake\|live`; Live exit ≠ 0 nếu Fake bật hoặc provider chưa sẵn; nội dung nonce tránh cache |

**Regression Fake:** m1/m2/m3/m3s/m4 + api/api02 + `single-translate-acceptance` mode=fake = 0 failures. PHP lint OK.

**Fixture Fake gần nhất** (`trans_single_translate_ids`): nonce `m3s-20261217062803-K0qdxV`

| Đối tượng | VI → EN | URL VI / EN (khi publish tạm) |
|---|---|---|
| Post | 2108 → 2111 | `/trans-m3s-post-…/` · `/en/en-bai-m3s-…/` |
| Page A | 2109 → 2113 | `/trans-m3s-a-…/` · `/en/en-trang-a-m3s-…/` |
| Page B | 2110 → 2118 | cùng `[block id="2114"]` |
| UX Block | 2107 → 2114 | draft sau nghiệm thu |

Jobs ví dụ: 506/507/509 `draft_created` http=0 (Fake); proposal 510 apply giữ SEO `Manual EN SEO after proposal`, slug/status draft.

**Trình duyệt / guest (Fake fixture nội dung):** VI publish OK; publish tạm EN → hreflang `en`+`vi`, title SEO tay, nội dung `EN:` (Fake); hoàn nguyên draft → guest `/en/…` redirect về `/` (không lộ nháp).

### Nghiệm thu M3.S menu + footer (17/12/2026)

**Nguyên nhân `/en/` trống menu:** Polylang Free khi `nav_menus[theme][location][en]` trống gán location = `0` (không phải thiếu item). Fallback Trans: dùng menu VI + remap link lúc render; menu EN đã gán được ưu tiên.

**Nhãn Việt trên `/en/` (17/12/2026, tái hiện guest):** không phải cache browser và không phải nhãn Việt lưu trong menu EN. Polylang chỉ còn `primary`/`primary_mobile` → VI `#8`; thiếu `en` → fallback VI (URL remap, title VI nếu object EN chưa có tiêu đề EN). Menu EN `#20` (`main EN`, source `#8`) đã có nhãn Home/Register/… Runner `m3s-chrome` từng gỡ gán EN fixture mà **không khôi phục** production → đã sửa snapshot/restore `nav_menus` + `trans_menu_maps`.

**Cấu hình Agnes hiện tại:**

| Hạng mục | Giá trị |
|---|---|
| Vị trí | `primary` + `primary_mobile` → EN `#20` / VI `#8`; `footer` location trống |
| Menu VI | `#8` `main` (giữ nguyên) |
| Menu EN | `#20` `main EN` (Trans quản lý; gán lại, không dịch lại) |
| Guest `/en/`, `/en/58win-registration/` | `#575` Home → `/en/` · `#576` Register 58WIN → `/en/58win-registration/` · `#585` News → `/en/uncategorized-en/` |
| Ẩn thiếu EN | Đăng nhập/Nạp/Rút/App/Casino… không hiện (đúng quy tắc) |
| CTA | VI theme_mod giữ; EN option `Sign Up + 58K` / `Log In`; 2 nút cùng URL ngoài inviteCode — giữ |
| Lang switcher | Chưa gán trong header/menu; hreflang Rank Math `/dang-ky-58win/` ↔ `/en/58win-registration/` giữ |
| Cache | LiteSpeed purge sau gán/refresh |

**Link điều hướng EN:** `EnNav` + `MenuFrontend` remap khi lang=en; ẩn leaf thiếu bản Anh; fallback overlay tiêu đề object EN (không gọi API lúc khách mở trang). Admin: badge fallback VI, **Gán menu EN hiện có**, relabel có preview, **Làm mới đích link** chỉ URL.

### Nghiệm thu M3.S chrome labels + caption (17/12/2026)

**Nguồn chuỗi đã đối chiếu (Agnes / Flatsome 3.19.11 / Easy TOC 2.0.76):**

| Chuỗi guest | Nguồn thật |
|---|---|
| CTA `ĐĂNG KÝ + 58k` / `ĐĂNG NHẬP` | `theme_mod` `header_button_1` / `header_button_2` — render `element-button-1/2.php`; desktop `header_elements_left/right`; mobile `header_mobile_elements_bottom` có `button-1`. Link ngoài inviteCode — giữ nguyên. |
| `MỤC LỤC` | Easy TOC option `heading_text` qua `ez_toc_get_option_heading_text`; meta `_ez-toc-header-label` trống trên 277/568. |
| Ba figcaption | Shortcode `[caption id="attachment_279\|281\|280"]…[/caption]` trong `post_content` (không phải figcaption Gutenberg; attachment excerpt 279/281 trùng chữ nhưng guest lấy thân shortcode). |

**Ship:** `ThemeChromeLabels` (option `trans_chrome_labels`) + UI mục 4 trên Trans Menu & Footer; filter theme_mod CTA + `ez_toc_get_option_heading_text` chỉ khi `pll_current_language=en`; link CTA nội bộ qua `EnNav::resolve_url`. Caption: `[caption]`/`[wp_caption]` là WRAPPER + boundary Segments; dịch thân + `caption="..."`; img/a trong caption giữ raw. Không sửa Media Library.

**Staging đã ghi:** nhãn EN `Sign Up + 58K` / `Log In` / `Table of Contents`; trang EN `#568` sửa riêng 3 caption (giữ ID/slug/publish/SEO tay). VI `#277` và theme_mod VI không đổi.

**Guest logged-out:** `/en/register-with-58win/` — CTA EN, TOC EN, 3 caption EN; `/` và `/dang-ky-58win/` — CTA/TOC/caption VI.

**Regression:** m1 + api (mock) + m3s + m3s-chrome = 0 failures. Bản dịch caption hàng loạt qua Agnes API thật còn chờ proposal từng bài (Fake/mock đã chứng minh payload + ghép).

### Nghiệm thu M3.S canonical + Rà link nội bộ (17/12/2026)

**Nguồn canonical trùng (đã đối chiếu HTML guest):**

| Nguồn | Hook | Hành vi trên `/en/` |
|---|---|---|
| `custom_flatsome::my_rel_canonical` (child theme) | `wp_head` 10 | Gọi lại `rel_canonical()` → permalink trang chủ EN (`/en/`) |
| Rank Math `Head::canonical` | `rank_math/head` trong `wp_head` 1 | `is_front_page()` ép `home_url()` không lọc ngôn ngữ → `/` |

**Ship (chỉ trong Trans, không sửa theme/Rank Math/core):**

1. `Canonical` — gỡ `my_rel_canonical` + `rel_canonical`; giữ Rank Math làm nguồn duy nhất; filter `rank_math/frontend/canonical` sửa Home theo `pll_get_post`/`pll_home_url`; strip `nocache`/utm; cảnh báo meta Rank Math tay lệch ngôn ngữ (không ghi đè hàng loạt); giữ `item?pubID`.
2. `EnLinkScan` — trên màn sửa bài/trang/UX Block EN: **Rà link nội bộ** → bảng hiện tại / đề xuất EN / trạng thái → chọn → áp dụng. Nonce + `edit_post` + `content_hash` chống ghi đè khi bài đổi giữa preview/apply. Dùng `EnNav` (không ghép `/en/`+slug). Quét `<a href>` + shortcode `link`/`href` (Flatsome CTA). Block nhúng: liệt kê bản EN của block để sửa đúng chỗ; không sửa block VI. Re-scan sau apply = 0 thay đổi.
3. `Relations::remap_internal_links` dùng `EnNav::rewrite_html` (kể cả shortcode); thiếu đích EN **giữ** URL gốc + pending.

**Guest Agnes:**

| URL | Canonical | Ghi chú |
|---|---|---|
| `/` | 1 × `http://localhost:8080/` | hreflang vi↔en |
| `/en/` | 1 × `http://localhost:8080/en/` | trước: 2 thẻ (`/` + `/en/`) |
| `/en/?nocache=…` | 1 × `/en/` (không kèm nocache) | |
| `/en/register-with-58win/` | 1 × permalink EN | |
| `/dang-ky-58win/` | 1 × permalink VI | |

**Home EN `#566`:** 2 link nội dung (`58Win` + URL hiển thị) `http://localhost:8080/` → `/en/` qua EnLinkScan; slug/status/SEO Rank Math giữ. Re-scan updatable=0.

**URL nội bộ còn chờ bản Anh (quét EN publish, EnLinkScan):**

| URL | Ghi chú |
|---|---|
| `http://localhost:8080/dang-nhap-58win/` | Thiếu EN publish — giữ VI trong nội dung cho biên tập quyết định |

**Regression:** `m3s-canonical-links-runner` + m3s-chrome + m3s + m1 + api + api02 = 0 failures. PHP lint OK.

```sh
docker compose --profile tools run --rm -e TRANS_USE_FAKE_PROVIDER=1 \
  wpcli eval-file wp-content/plugins/Trans/tests/m3s-canonical-links-runner.php
```

### Nghiệm thu M3.S caption escape + CTA EnNav + tách Đề xuất (17/12/2026)

**Case đã sửa**

1. **Caption attr/body ký tự đặc biệt** — `CaptionShortcode::format_assignment` / `format_body`; Segments `caption_attr`/`caption_body` + Flatsome Fake path. Apostrophe/`"`/`&`/`[`/`]` parse + `do_shortcode` OK, không double-encode hiển thị.
2. **CTA EN không về VI** — `EnNav::resolve_url` cho cả desktop/mobile; thiếu/nháp/wrong-lang → ẩn `button-1/2` khỏi theme_mod elements; ngoài giữ URL. Admin bảng trạng thái CTA.
3. **Đề xuất ≠ Lưu** — `suggest()` chỉ transient preview; `save()` mới ghi option; Bỏ đề xuất / lỗi API giữ nhãn đã lưu. Guest chỉ đổi sau Lưu.

**Không đụng:** EN `#568` (publish, caption EN giữ), baseline 97/334, Bulk live khóa, core/theme/Easy TOC.

**Live Agnes (API thật, không Fake):** fixture VI `#786` → EN draft `#787` (`trans-live-caption-…`); `http_requests=1`, model `agnes-3.0-flash`, tokens prompt 372 / completion 106, cache_hits 0. Caption attr `caption="Skip"` (dịch ngắn từ “Đừng bỏ qua”) — shortcode_parse_atts + render `<img>` OK. Script: `tests/_live-caption-fixture.php`.

**Live JSON mode (API thật):** `tests/_live-json-mode-fixture.php` — VI `#683` → EN draft `#684`, job `#61` `draft_created`, `http_requests=1`, HTTP 200, payload có `response_format.json_object`, model `agnes-3.0-flash`, tokens prompt 408 / completion 176, cache_hits 0. Mock api-runner: Agnes có field / provider khác không / probe không gắn / thiếu·thừa·trùng ID / truncated / HTTP 400 `response_format` không retry.

**Quét caption VI còn sót trên EN:** 0 bài (heuristic dấu thanh trong `[caption]`). Proposal hàng loạt: không tự áp.

**Regression:** m1 / api / api02 / m3s / m3s-chrome = 0. `single-translate-acceptance` fake: nội dung OK; baseline 578/579/936/937 vẫn thiếu trên staging (đã ghi nhận trước).

**Guest:** `/en/register-with-58win/` — CTA EN + TOC EN + caption EN; CTA staging = external → hiện. VI không đổi.

**Agnes còn thiếu đích EN (báo riêng — nhãn EN ≠ đã có đích):**

| Mục | Nguồn | Ghi chú |
|---|---|---|
| Register / Login / Deposit / Withdraw / Download App | page `277`…`305` | Chưa có bản Anh publish |
| Sports / Casino / Cockfighting / Fish Table | term `7`/`5`/`10`/`9` | Chưa có term EN → guest từng về `/` |
| News header vs footer | term `1`→`16` Uncategorized; footer `/tin-tuc/` | Cùng mục đích tin; slug/nhãn EN cần biên tập tay |

**Chỉnh tay còn lại:** xuất bản/tạo trang·term EN ở bảng trên; SEO tay; widget/chuỗi tĩnh ngoài UX Block footer; proposal/chỉnh caption các bài EN khác (ngoài `#568`).

**Regression thêm:** `tests/m3s-chrome-runner.php` (Fake) = 0 failures (gồm EnNav/ẩn leaf/refresh/audit/footer rewrite). `m3s-runner.php` = 0. PHP lint OK. Admin: Settings → **Trans Menu & Footer**.

**Tài liệu SEO (17/12/2026):** [docs/seo-en-chrome/Huong-dan-SEO-Header-Footer-Trang-Bai-EN.md](docs/seo-en-chrome/Huong-dan-SEO-Header-Footer-Trang-Bai-EN.md) — bước menu/footer/trang/bài + checklist xác minh + ảnh mẫu từ staging.

```sh
docker compose --profile tools run --rm -e TRANS_ACCEPTANCE_MODE=live \
  wpcli eval-file wp-content/plugins/Trans/tests/single-translate-acceptance.php
# Fake:
docker compose --profile tools run --rm -e TRANS_ACCEPTANCE_MODE=fake -e TRANS_USE_FAKE_PROVIDER=1 \
  wpcli eval-file wp-content/plugins/Trans/tests/single-translate-acceptance.php
docker compose --profile tools run --rm -e TRANS_USE_FAKE_PROVIDER=1 \
  wpcli eval-file wp-content/plugins/Trans/tests/m3s-runner.php
docker compose --profile tools run --rm -e TRANS_USE_FAKE_PROVIDER=1 \
  wpcli eval-file wp-content/plugins/Trans/tests/m3s-chrome-runner.php
docker compose --profile tools run --rm -e TRANS_USE_FAKE_PROVIDER=1 \
  wpcli eval-file wp-content/plugins/Trans/tests/m3s-canonical-links-runner.php
```

---

## 1. Baseline để bắt đầu code

| Hạng mục | Quyết định |
|---|---|
| Môi trường | PHP 8.3 và MariaDB 11.4 theo Compose. Chốt phiên bản WordPress và plugin tối thiểu sau kiểm kê site. PHP 8.3 là mốc kiểm thử đầu tiên. |
| Plugin | Entry point `Trans/trans.php`, namespace `Trans`. Tách mã admin, tích hợp WordPress, dịch, jobs và CLI theo nhu cầu từng mốc. Dùng API WordPress và các callback kích hoạt có kiểm tra lỗi. |
| Ngôn ngữ | Cấu hình slug nguồn `vi`, slug đích `en`, locale Anh mặc định `en_US`. Kiểm tra ngôn ngữ đã khai báo trong Polylang trước enqueue. |
| Khả năng chạy | Khi thiếu Polylang hoặc API thật, hiển thị chẩn đoán và vẫn chạy fixture/unit test. Dùng provider giả lập trong test để chạy luồng dịch xác định. |
| Worker | Một implementation dùng chung. Dịch lẻ: enqueue nền + Cron/`wp trans work`. **không** ưu tiên runner nền Bulk lúc này. |
| Bài và quyền | `post`, `page`, `blocks`. Người có quyền sửa đối tượng nguồn và tạo đối tượng đích được gửi dịch. Xem và áp dụng cập nhật kiểm tra quyền trên hai đối tượng. |
| Xuất bản | Dùng thao tác biên tập WordPress cho bản Anh mới. Giữ slug đích ổn định sau lần xuất bản đầu. Mọi cập nhật tự động về liên kết sau publish phải đi qua kiểm tra version và đề xuất nếu chạm nội dung đã biên tập. |
| Tương thích | Một bộ định tuyến ngôn ngữ hoạt động trên pilot. Kiểm thử plugin còn lại ở trạng thái tương ứng trước khi áp dụng lên site thật. |

### Tích hợp Polylang đã thống nhất

Trans và Polylang Free được cài riêng. Trans gọi API công khai của Polylang qua một adapter phụ trách kiểm tra ngôn ngữ, tìm bản dịch và gán/liên kết đối tượng. Worker, admin và CLI dùng chung adapter. Quan hệ Việt–Anh do Polylang quản lý; Trans lưu trạng thái xử lý và fingerprint. Khi Polylang hoặc slug `vi`/`en` chưa sẵn sàng, thao tác dịch hiển thị lý do và chờ cấu hình. Dùng adapter giả lập cho kiểm thử độc lập và xác minh mapping với Polylang thật trước khi đóng M1.

## 2. Hợp đồng dữ liệu và các tình huống dễ lỗi

### Các bảng dự kiến

| Bảng theo prefix site | Trường và ràng buộc chính |
|---|---|
| `trans_targets` | `id`, `object_type`, `source_id`, `target_lang`, `target_id`, `applied_source_hash`, `applied_target_hash`, timestamps. Unique trên loại đối tượng, ID nguồn và ngôn ngữ đích. Đọc đối chiếu mapping Polylang trước khi ghi. |
| `trans_batches` | ID, loại yêu cầu, người yêu cầu, bộ lọc, trạng thái và thời điểm. Cột ngân sách/giá cũ giữ tương thích; luồng mới không bắt buộc. (**tạm dừng mở rộng** M4 live). |
| `trans_jobs` | ID, target ID của Trans, batch ID tùy chọn, hash nguồn, version chính sách dịch, trạng thái, attempts, available_at, lease_until, claim_token, kết quả và lỗi đã rút gọn. |
| `trans_segments` | Cache key dạng hash, bản Anh đã kiểm tra, phiên bản adapter/prompt, provider/model, timestamp. |
| `trans_proposals` | Job ID, target ID của Trans, hash nguồn và hash bản đích lúc tạo, payload trường đề xuất (title/excerpt/content — **không SEO**), trạng thái và người/thời điểm duyệt. |

Dùng schema version, prefix của từng site, UTC cho timestamp và migration tăng dần có thể chạy lại. Claim job bằng cập nhật có điều kiện và token. Không giữ khóa trong lúc gọi AI.

### Quy tắc nghiệp vụ

- Job đọc đúng snapshot đã enqueue. Nếu nguồn đổi trước khi áp dụng, kết quả cũ được ghi nhận quá hạn. Nếu đích đổi sau khi tạo đề xuất, yêu cầu tạo lại diff trước khi duyệt.
- Fingerprint (`of_source` / `of_target`) = hash nội dung (type + title + excerpt + content). **Không** gồm Rank Math. Baseline cũ (hash kèm SEO) được nhận là `legacy_seo` và coi như đã đồng bộ nếu vẫn khớp.
- Bản Anh đã tồn tại chỉ được nhận làm đích khi mapping xác định được. Slug giống nhau không đủ.
- Trước khi trang tiếng Anh dùng UX Block đích, xác minh block có bản Anh hoặc dịch lồng; thất bại thì giữ tham chiếu gốc và cảnh báo.
- Rank Math trên bản Anh: chỉ biên tập tay. Apply proposal không ghi meta SEO.

## 3. Các mốc triển khai

| Mốc | Việc thực hiện | Điều kiện qua mốc |
|---|---|---|
| **M0 · Kiểm kê và fixture** | Kiểm kê phiên bản, trạng thái plugin, permalink, trang chủ, các shortcode và UX Block thực có. | Có bảng phiên bản, fixture, đầu ra dự kiến. |
| **M1 · Một bài dịch hoàn chỉnh** | Entry point, cấu hình API, migration, adapter Polylang, worker, nút tạo bản dịch, Classic HTML. | **Đã đóng.** |
| **M2 · Flatsome và quan hệ** | Shortcode bảo toàn cấu trúc; `blocks` + `[block]`; term/trang cha/link nội bộ. Rank Math **không** còn trong luồng dịch lẻ (đổi từ lúc đóng M2). | **Đã đóng** phần Flatsome/block; SEO tay theo ưu tiên hiện tại. |
| **M3 · Dịch lại và duyệt** | Proposal, diff, CAS apply, fingerprint nội dung. | **Đã nghiệm thu** + chỉnh `m3.api.4` (bỏ SEO khỏi fingerprint/proposal). |
| **M3.S · Dịch lẻ hoàn thiện** | Post/Page/UX Block; SEO tay; drain đúng job; Warnings; menu/footer Flatsome; `EnNav` link EN; canonical một nguồn; Rà link nội bộ EN. | **Fake + chrome + canonical/links đạt.** Agnes: Home EN `#566` đã sửa link; còn `dang-nhap-58win` chờ EN. |
| **M4 · Dịch hàng loạt và WP‑CLI** | Bộ lọc, batch (không giá/cap), CLI. Hàng đợi nền dịch lẻ/nhóm nhỏ đã ship. | **Tạm dừng** Bulk live. Start Fake OK; live chờ `live_start_lock`. |
| **M5 · Xuất bản giới hạn và bàn giao** | Xuất bản nhóm nhỏ, sitemap/cache, runbook. | Sau khi M3.S ổn định trên pilot. |

### Trạng thái M2 trên staging (17/12/2026) — đã đóng nghiệm thu Flatsome

**Policy lúc đóng M2:** `m2.api.1` (sau lên `m3.api.*`). Provider lấy từ Settings.

**Fixture nghiệm thu live (lưu `trans_m2_acceptance_ids`):** block `1096→1102`; trang A `1097→1099`; trang B `1098→1100`; SEO `1106→1107` (nháp). Baseline M1 `936→937` job 205 giữ nguyên. Trang chủ `97`, bài `334`, danh mục `ban-ca-58win` không đổi.

**Shared UX Block:** hai trang Anh cùng `[block id="1102"]`.

**Shortcode Flatsome đã hỗ trợ**

| Nhóm | Thẻ | Hành vi |
|---|---|---|
| Chữ trong thuộc tính | `title` (`text`, `link_text`), `button` (`text`), `accordion` / `accordion-item` / `tab` / `featured_box` / `follow` (`title`) | Dịch giá trị thuộc tính hiển thị |
| Wrapper layout | `section`, `row`, `col`, `col_grid`, `ux_banner`, `ux_banner_grid`, `text_box`, `ux_slider`, `ux_text`, `ux_gallery`, `accordion`, `accordion-item`, `tabgroup`, `tab`, `featured_box`, `message_box`, `page_header` | Giữ thẻ/attrs kỹ thuật; dịch HTML bên trong |
| Tự đóng kỹ thuật | `ux_image`, `ux_hotspot`, `gap`, `divider`, `blog_posts`, `block` | Giữ nguyên ID ảnh, layout, tham chiếu block |
| Lạ | mọi thẻ khác | Giữ nguyên + cảnh báo `_trans_unsupported` |

**UX Block:** post type `blocks`; `[block id]` theo ID hoặc slug; một bản Anh dùng chung; chống trùng qua Polylang; phát hiện tham chiếu vòng.

**Rank Math (cập nhật m3.api.4):** không dịch/ghi trong Worker dịch lẻ hay Proposals apply. Biên tập viên nhập SEO trên bản Anh. Các khóa tham chiếu vẫn liệt kê trong `RankMath::KEYS` cho tương thích / Bulk sau này.

**Adapter còn thiếu (ghi nhận):** nhãn widget/breadcrumb tĩnh ngoài UX Block, JSON-LD trong `<script>`, shortcode Flatsome ngoài bảng trên. *(Menu + footer Theme Options UX Block: đã có trong M3.S chrome. Alt ảnh: ImageAlt. FakeProvider chỉ qua bootstrap kiểm thử; TranslationQuality chặn EN:+nguyên văn / verbatim trước khi ghi.)*

### Trạng thái M3 trên staging (17/12/2026) — hardening + nghiệm thu live + m3.api.4

**Policy:** `m3.api.4` (từ `m3.api.3`: fingerprint và proposal **bỏ Rank Math**). Schema proposals không đổi DDL.

**Luồng:** nguồn đã có bản Anh → “Tạo đề xuất cập nhật bản Anh” → worker → proposal (title/excerpt/content) → diff trên màn sửa bản Anh → Áp dụng / Bỏ. Apply CAS; giữ ID/slug/status/**SEO tay**; conflict chỉ khi nguồn/đích **nội dung** đổi.

**Hardening đã sửa (giữ)**

| Mức | Vấn đề | Cách xử lý |
|---|---|---|
| P0 | Apply song song | CAS `pending→applying→applied` |
| P1 | Đích đổi lúc worker đang dịch | Checkpoint baseline + stale `target_changed` |
| P1 | Hai pending cùng đích | `stale_other_pending` |
| P1 | Cache fake/live lẫn | Cache key thêm `fake`/`live` |
| P1 *(m3.api.4)* | SEO tay gây conflict / “cần dịch lại” | Fingerprint chỉ nội dung; không ghi SEO khi apply |

**Fixture live cũ:** `trans_m3_live_ids`. Baseline 97/334/578↔579/936→937 giữ nguyên.

**Kiểm thử regression**

```sh
docker compose --profile tools run --rm -e TRANS_USE_FAKE_PROVIDER=1 wpcli eval-file wp-content/plugins/Trans/tests/m1-runner.php
docker compose --profile tools run --rm wpcli eval-file wp-content/plugins/Trans/tests/api-runner.php
docker compose --profile tools run --rm wpcli eval-file wp-content/plugins/Trans/tests/api02-runner.php
docker compose --profile tools run --rm -e TRANS_USE_FAKE_PROVIDER=1 wpcli eval-file wp-content/plugins/Trans/tests/m2-runner.php
docker compose --profile tools run --rm -e TRANS_USE_FAKE_PROVIDER=1 wpcli eval-file wp-content/plugins/Trans/tests/m3-runner.php
docker compose --profile tools run --rm -e TRANS_USE_FAKE_PROVIDER=1 wpcli eval-file wp-content/plugins/Trans/tests/m3s-runner.php
docker compose --profile tools run --rm -e TRANS_USE_FAKE_PROVIDER=1 wpcli eval-file wp-content/plugins/Trans/tests/m4-runner.php
docker compose --profile tools run --rm -e TRANS_ACCEPTANCE_MODE=fake -e TRANS_USE_FAKE_PROVIDER=1 \
  wpcli eval-file wp-content/plugins/Trans/tests/single-translate-acceptance.php
```

### Trạng thái M4.3 (17/12/2026) — **tạm dừng** (giữ nguyên đã ship)

**Policy lúc đóng M4.3 mock:** `m3.api.3` (nay site lên `m3.api.4` cho dịch lẻ). **Schema:** v7 — `trans_http_attempts`.

Đã ship (không mở rộng tiếp lúc này): `BatchExecution`, claim Bulk, dual-batch, cancel, Start Fake. HTTP Bulk không phụ thuộc giá/cap. Start live vẫn `live_start_lock`.

**Còn thiếu khi mở lại M4:** bỏ `live_start_lock` sau live smoke provider; pause/resume thủ công; CLI batch tick; rate limit toàn cục. **Không** đưa lại báo cáo chi phí/token vào sản phẩm.

**Không** tự mở pilot Bulk Agnes trong giai đoạn M3.S.

### Hướng dẫn cho lượt nối API thật (dịch lẻ)

- Agnes chỉ là cấu hình staging. Base URL và model từ Settings; client Chat Completions chung.
- Bộ tách/ghép segment: tiêu đề, H2/H3, đoạn, thuộc tính Flatsome hiển thị. Không gửi segment Rank Math.
- Glossary trong payload; cache theo policy version (`m3.api.4` tách khóa mới).
- Báo cáo mỗi job: segments, cache hit, HTTP (không bắt buộc token/tiền trên UI).
- Giữ fixture 578 ↔ 579 cho FakeProvider. Fixture nghiệm thu dịch lẻ: `trans_single_translate_ids` (không đụng baseline).

## 4. Ma trận kiểm thử tối thiểu

| Mã | Tình huống | Kết quả cần kiểm tra |
|---|---|---|
| WP-01 | Gốc chưa gán ngôn ngữ hoặc có bản Anh sẵn | Đọc đúng mapping, hiển thị việc cần xử lý, giữ nguyên đối tượng hiện có. |
| WP-02 | Bấm hai lần, CLI và UI xử lý cùng bài | Một đích hợp lệ hoặc mục cần đối chiếu. |
| WP-03 | Nguồn hoặc bản Anh **nội dung** đổi trong khi dịch | Phát hiện xung đột; SEO-only không conflict. |
| HTML-01 | Entity, Unicode, HTML lồng, shortcode, script, liên kết | Dịch phần được phép, giữ cấu trúc. |
| UX-01 | Banner, CTA, block dùng chung | Layout, ID block Anh dùng chung, cảnh báo block thiếu. |
| SEO-01 | SEO tay trên nháp/publish Anh | Không bị dịch lẻ/proposal ghi đè; fingerprint bỏ qua Rank Math. |
| SEO-02 | Nháp Anh | Khách không mở nháp qua URL công khai / chuyển ngôn ngữ. |
| API-01 | 401, 429, 5xx, timeout, JSON lỗi | Báo lỗi đúng loại, không ghi bản dịch hỏng. |
| API-02 | Thuật ngữ / cache / glossary | Nhất quán theo ngữ cảnh và khóa cache. |
| OPS-01 | Dừng rồi tiếp tục (job lẻ) | Mục xong được giữ. *(Bulk OPS tạm dừng.)* |

## 5. Lệnh kiểm kê staging

Chạy từ thư mục `multi-lang/`. Service `wpcli` thuộc profile `tools`.

```sh
docker compose --profile tools config --quiet
docker compose ps
curl -fsS -o /dev/null http://localhost:8080/
docker compose --profile tools run --rm wpcli core version
docker compose --profile tools run --rm wpcli plugin list --fields=name,status,version
docker compose --profile tools run --rm wpcli theme list --fields=name,status,version
docker compose --profile tools run --rm wpcli option get permalink_structure
docker compose --profile tools run --rm wpcli option get show_on_front
docker compose --profile tools run --rm wpcli post list --post_type=blocks --fields=ID,post_name,post_status
docker compose exec -T wordpress ls -ld /var/www/html/wp-content/plugins/Trans
```

## 6. Điểm bắt đầu cho người code (M3.S)

1. Giữ engine dịch lẻ: Enqueue → Worker → Relations (block/link) → draft + Polylang. Không mở Bulk live.
2. Rank Math chỉ tay; fingerprint `of_post`; proposal không payload SEO.
3. Menu/footer/link/chrome: `EnNav` / `MenuSync` / `MenuFrontend` / `FooterSync` / `ThemeChromeLabels` / `ThemeChromeAdmin` — không sửa Flatsome/Polylang/Easy TOC/core.
4. Caption: `FlatsomeShortcodes` + `Segments` boundary `[caption]`/`[wp_caption]`; không ghi đè attachment.
5. Chạy `m3s-chrome-runner` + `m3s-runner` + `m1-runner` + `api-runner` + `single-translate-acceptance` (fake rồi Agnes).
6. Trên Agnes: **Lưu nhãn EN** (CTA/TOC); **Làm mới đích link**; **Kiểm tra link tiếng Anh**; proposal/chỉnh caption bài EN đã có; xuất bản trang/term EN còn thiếu.

Mỗi mốc bàn giao kèm phiên bản đã kiểm thử, kết quả đạt/chưa đạt, thay đổi schema/policy và cách chạy lại.

## Internal link maintenance

- Trans → Link nội bộ has a persisted per-post URL index (schema 12), status counts, paginated rows, a 30-day change log, scan-only, full sync and an automatic toggle.
- WP-Cron reacts to post/term/Polylang mapping changes via indexed dependency IDs, with a five-minute watchdog and a bounded daily inventory sweep (50 IDs per seed, 10 work items and approximately five seconds per execution by default).
- Missing, unpublished, ambiguous or unknown destinations retain their current URL. Historic identities can recover old permalinks when the URL no longer resolves. No URL is inferred from an English prefix or a slug suffix. The parser changes anchors and supported Flatsome URL attributes, leaving text, images, external URLs, anchors, comments and code alone.
- Link maintenance checks the current target language/status, skips active editor locks and active translations/proposals, and updates post content with an optimistic compare-and-swap. Other post columns, including publication status and slug, stay untouched. WordPress revisions and object cache are refreshed; LiteSpeed is purged for the affected post (once for shared UX blocks per batch). Other page-cache integrations can subscribe to `trans_internal_links_updated`.
- Production: system cron should run WP-Cron every minute, including if automatic WordPress cron is disabled. Alternatively schedule `wp trans links --limit=10` independently from `wp trans work`. The existing CLI translation supervisor also checks due link tasks before running and every ten seconds while idle or paused. The Link nội bộ page supplies authenticated bounded background requests as a fallback for unavailable loopback. `wp trans links --scan` and `--sync` request a full pass; subsequent invocations continue pending work. Link maintenance does not use translation API credentials or block on a paused translation worker.
- Regression: `php tests/link-content-runner.php` (set `WP_ROOT` to a WordPress installation if needed); test database: `wp eval-file wp-content/plugins/Trans/tests/link-sync-runner.php`.

## Dịch danh mục & thẻ (schema 14)

- Tab Hàng đợi → Danh mục & thẻ quản lý taxonomy riêng (không dùng post ID làm term ID). Các taxonomy bật Polylang mới được xử lý.
- Dùng Translator chung cho tên, HTML description, caption, alt inline và alt attachment; chuyển Rank Math term meta, giữ biến SEO. Bản dịch taxonomy có hiệu lực ngay khi lưu (WordPress không có trạng thái draft cho term).
- Job riêng durable, unique active_source, global DB advisory lock và kiểm tra fingerprint nguồn/đích/provider trước khi lưu. Dịch trực tiếp không lệ thuộc bật/tắt cron; job nền theo công tắc worker chung, WP-Cron watchdog và CLI. Nhật ký kỹ thuật lưu cùng lịch sử term jobs.
- Tạo mới slug từ tên dịch; sửa/dịch lại giữ ID và slug EN. Bản EN mồ côi chỉ được nhận sau khi admin chọn và xác minh chưa liên kết VI khác. Không nhận term_exists làm bản dịch.
- Dịch cha trước con. Worker bài viết chỉ ánh xạ term EN đã liên kết hoặc xếp dependency một lần ngoài Bulk; không phát sinh phí ngoài budget Bulk. Sau khi term dịch xong, gắn bổ sung cho các bản EN liên quan theo lô 100, không xóa gán thủ công.
- Rà link description EN theo cursor (30 term/lượt watchdog); chỉ URL xác nhận, compare-and-swap description, giữ link chưa có đích. Hỗ trợ CLI khi WP-Cron bị tắt.
- Test tích hợp: `wp eval-file wp-content/plugins/Trans/tests/term-translation-runner.php` trên DB test với Polylang vi/en; fixture kiểm tra sửa orphan, giữ ID/slug, dịch description + SEO, dedupe, conflict, tạo mới.

### Production portability — site configuration and compatibility (18/12/2026)

- Runtime must not use test site IDs, names, brands, URLs, slugs or Docker ports. The supported language pair is still Polylang `vi` → `en`; the URL directory/route is not derived from the language slug.
- EnNav and LinkSync now share a conservative same-origin (scheme, host, effective port, WordPress home subdirectory) URL scope. Resolve actual language home URLs, post IDs and verified term permalinks. Unknown/ambiguous routes remain unchanged, including different-domain language modes and unsupported query routes (not claimed as supported until integration acceptance).
- Canonical/breadcrumb use actual home URLs; manual canonical values are not inferred from `/en/`. Removed the test child theme's `item?pubID` exception from the core; a site-specific adapter may use `trans_canonical_url` if required. `trans_duplicate_canonical_callback` allows a trusted adapter to identify a known duplicate canonical callback; unknown callbacks remain untouched.
- Frontend label dictionary can be extended/overridden via `trans_frontend_label_map`; `trans_frontend_heading_shortcodes` is an explicit allowlist for returned shortcode headings. Known legacy echo-based child-theme callbacks remain isolated and can be disabled with `trans_legacy_child_theme_labels`. No full-page output replacements or theme source edits.
- Default WP-Cron URL is untouched. Local HTTP port mapping only: define `TRANS_CRON_LOOPBACK_PORT` in that site's wp-config.php (e.g. 80 if Apache really listens on 80 within the local container). HTTPS and non-loopback URLs are never rewritten by this compatibility path. Production should use host/system cron or WP-CLI worker independent of frontend visits; never add the local override to all production sites.
- Queue enqueue advisory lock now includes DB name and table prefix, avoiding unrelated sites blocking each other on a shared DB server. Deployment: stop/drain old enqueue requests before replacing the code, restart persistent external workers after upgrade, and do not mix old/new plugin versions against one site's DB during rollout.
- Acceptance: run url-audit, cron-portability (default and opt-in), frontend-labels, category-permalinks, link-content, and term-link-progress standalone suites; then integration tests in at least two distinct WordPress installations with different child theme/permalink layouts, plus shared-host/CLI cron validation. Do not claim production readiness from the single test site's data.

### Production Phase 4 — translation structure and quality (18/12/2026)

- Shared segment engine (manual, queue, posts/pages, UX Blocks, taxonomy): enforce exact placeholder sequence, not just count; restore in one pass; restore markup-only sentence tails without emitting internal markers. Existing cache entries are still validated before use. Live unchanged brand names, hashtags, email addresses and English text remain allowed; synthetic EN: output remains rejected.
- Separate supported Flatsome textual shortcode attributes into plain-label segments, preserving existing attribute syntax/quotes and safely encoding translated attribute values. Preserve layout, media and routing attributes, literal escaped shortcodes, explicit self-closing syntax and protected markup (comments, scripts, styles, code/pre, textarea, template, xmp). Unknown paired shortcodes stay intact with warnings; unknown standalone openings must not consume the remainder of the document. Unsupported custom shortcode attributes are still intentionally not translated automatically.
- Inline image alt and caption attributes use lexical attribute matching; empty decorative alts/captions and unrelated data attributes remain intact. Post/term EN media-alt overlays require verified EN context; shared media is not overwritten. Plain text URLs and email addresses are protected with placeholders; no URL based on a guessed EN slug.
- API finish reasons indicating interrupted generation fail closed, with known token usage retained. Logs distinguish order-only placeholder failure from missing/extra/duplicated placeholders. Existing quality gate still protects target drafts and cache. No schema change or full-cache reset.
- Regression: php tests/translation-structure-runner.php (set WP_ROOT for the real WP shortcode parser), php tests/job-log-runner.php. Run the existing standalone portability and link suites. Integration gate remains: FakeProvider and real provider tests in isolated WordPress DBs, including Flatsome parent-only and child-theme configurations, before rolling out to production. Next phase: worker lifecycle, bounded retry and observability, then integration acceptance.

### Production Phase 5 — worker recovery and operational safety (18/12/2026)

- Plugin 0.5.1, additive schema 15: per-request auto_retries counts both expired-lease recoveries and deferred rate-limit retries. Keep lifetime attempts for diagnostics. Explicit requeue resets only auto_retries. Existing jobs, cache and post/term tables are not deleted. A running row without a lease is also treated as recoverable.
- Single normal queued create: after the existing bounded HTTP retry policy returns rate_limit, defer for 60, 120, then 240 seconds (shared maximum of three automatic re-attempts). No additional whole-job retries for timeouts, 5xx, JSON/placeholder errors, auth, Bulk, manual/direct or fresh proposals. Existing per-HTTP bounded retries remain; provider charges after ambiguous transport failure cannot be guaranteed exactly once.
- Lease renewal, deferred retry and final state transitions are conditional on the current claim and a valid lease. An expired process cannot renew or report a successful write; a failed database CAS reports lost_claim. Recover up to three times, then require an explicit operator retry. A recovered proposal fails closed rather than replaying a potentially paid request. Recovery after Polylang link follows the original translate job, not the proposal path; use the verified draft identity and relations checkpoint, preserve an already finalized/edited slug. Incomplete or ambiguous artifacts need review; explicit retry of reconciliation checks mapping/permissions and draft identity first.
- Unhandled PHP exceptions isolate the job and preserve sanitized diagnostics; if the DB itself fails, leave the lease for recovery. Nested executions suspend and restore parent batch context. Re-read source/target post cache before important conflict checks; renew the claim before draft linking and after nested relation work.
- Arm a single-event recovery before processing; repair lost events via the existing five-minute watchdog even when no queue admin tab is open. Persistent CLI heartbeat every 30 seconds while idle. Paused background work does not block explicit direct calls. Production still needs a supervised WP-CLI loop or host/system cron (see previous section); WP-Cron cannot guarantee immediate execution with no traffic. Restart long-running workers on upgrade; do not mix schema/code versions in a single database.
- Taxonomy: reserve direct work separately from background pending jobs; clear stale unstarted reservations. Before each HTTP request verify the named DB lock. When a crashed running term job is found, fail for review instead of silently recreating a possibly inserted term. Persist the target ID and basic usage before moving to idempotent mapping. Link/term maintenance errors cannot disable the post CLI consumer.
- Regression: php tests/worker-recovery-runner.php, php tests/job-log-runner.php; integration tests in m1-runner.php (expired token, crash after link, maximum recovery count) and api-runner.php (429 backoff and cap). These DB-dependent suites must run only against an isolated fixture database, not production. Phase 6 pending: real PHP 8.3 / MariaDB / WP-CLI integration, process kill/restart, concurrent worker and direct request tests, real-provider usage and parent-only/child theme coverage.

### Production Phase 6 — isolated acceptance harness (18/12/2026)

- Added `tests/production/run.sh`, `compose.yml`, `fixture.php`, `cli-bootstrap.php` and `README.md`. Fresh private MariaDB database and fresh WordPress files per theme; source code only, no imported options, credentials or production volumes. Parent Flatsome and a generated minimal child are separate runs.
- Fixtures cover clean schema verification, simulated additive v14→v15 migration and idempotent repair, actual killed worker after durable Polylang linking, forced elapsed fixture lease then recovery/fencing, concurrent claims from two processes and an independent manual request, pause/resume, and the registered idle WP-CLI command consuming a newly queued job. Existing DB suites are run in each variant.
- Host verification: 186 standalone assertions across ten suites, 96 PHP files linted, JS and Bash syntax, Compose config, and diff whitespace checked. Existing EN homepage HTTP 200 (read-only smoke check). Docker daemon access was denied; **all DB/integration matrix results remain pending**, not production acceptance. Run `bash tests/production/run.sh all` from Trans on a host with Docker access; see README. Live provider, production-like scheduler and guest browser/SEO/performance validation remain independent staging gates. No release version bump or production data mutation for this test-harness change.

- Phase 6 harness portability follow-up (18/12/2026): user-run MariaDB started successfully, but first WP-CLI call could not see the WordPress installation under `/fixture`. Replace host TMPDIR bind mount (not necessarily shared by Colima) and nested source bind with a streamed code snapshot into a project-scoped `fixture_wp` named volume. Set disposable volume ownership and verify required WordPress/Trans files plus writable root from the real non-root CLI user before `wp core version` and `wp config create`. Bash syntax, Compose config and diff checks pass; repeat the Docker run on the host to confirm. Existing website volumes are untouched.

- Phase 6 user-run follow-up: named-volume transport verified by user log (WordPress 6.8.2 installed, Polylang activated). The `wp eval-file` fixture was rejected by PHP because its strict-types declaration is incompatible with the WP-CLI eval wrapper. Remove that declaration only from the eval-file entrypoint; normal plugin files and direct-include scripts retain strict mode. Local WP-CLI-style eval compilation and isolation guard pass. On macOS omit xattrs, mac metadata, ACLs and file flags when packing the code snapshot, avoiding Apple provenance archive warnings. Integration after bootstrap still needs rerun.

- Phase 6 user-run follow-up: core install, Polylang VI/EN and rewrite configuration pass. Bulk WP-CLI plugin activation returned without a success line; next process did not load Trans. Installed Polylang setup wizard can redirect and `exit(0)` from admin initialization, consistent with the symptom. Fixture now invokes real core `activate_plugin()` individually in the noninteractive eval context, clears the already-completed Polylang onboarding transient only in the isolated database, rechecks every active plugin and Trans bootstrap in a separate process, and switches theme via core API before checking actual active theme. Fixture and legacy test completion markers are mandatory; no silent exit is considered PASS. Also remove staging-specific fixed page/post assumptions from M1/M2/API/API02 checks: create a real independent test control and snapshot existing post fields/language + home/permalink/default-language settings before testing; compare afterward. Cleanup protects only IDs that actually existed at baseline, not new fixture rows coincidentally assigned old staging IDs. Local syntax/eval and whitespace checks pass; Docker rerun pending.

- Phase 6 actual parent-theme host run: verified all six plugins active on fresh load, PHP 8.3, WordPress 6.8.2, MariaDB clean schema and simulated v14→15 migration preserving an existing job, idempotent repair, Flatsome detection/UX Block registration, and two queued jobs. The crash test reached `after_link` but attempting to self-SIGKILL the WP-CLI process (container PID 1) did not terminate it; the fixture subsequently returned 1 rather than 137. Replace self-signaling with `tests/production/crash-supervisor.sh`: shell starts an actual PHP child, fixture marks the durable-link checkpoint and blocks, supervisor kills only that child, checks wait status 137 and prints a mandatory success marker. Recovery still verifies persisted running job, live-lease exclusion, explicit fixture lease expiration, same linked draft and stale-owner fencing. Local mock child test confirms actual SIGKILL and rejection of an early clean exit. Docker rerun pending; no production plugin runtime changes for this harness fix.

- Phase 6 subsequent parent-theme host run (18/12/2026): all dedicated worker tests passed (actual SIGKILL 137, live-lease exclusion, stale owner fencing, original draft recovery without duplicates, parallel worker contention, simultaneous direct translation, pause/resume, registered idle CLI consumption and cleanup). M1 reported `failures=0`. API runner reported one failure at the anonymous draft HTTP check (`draft_logged_out_status=0`); the fixture lacked a frontend HTTP service, so this is not evidence of a draft disclosure. Add a private PHP HTTP fixture using its own configured site URL, without published ports, disable cron only in that server process, and verify a published EN positive control before checking the translated draft. Reject transport failure and unexpected redirects. PHP/Bash syntax, Compose configuration and diff checks pass; Docker host rerun required for this HTTP check, remaining legacy suites and child theme. No production runtime or data changes in this follow-up.

- Phase 6 next host run (18/12/2026): parent worker fixtures still pass; M1 and API both `failures=0`. Private frontend health passes, guest published EN control HTTP 200 and draft HTTP 404. API02 has one incorrect assertion: same-run pending aliases are deduplicated, not reads of existing cached translations. Fix the test (unique mock model namespace, exact cold hit count and job report, expected one fewer API segment, all three repeated paragraphs restored, warm run equal result with all cache hits and zero requests). Local structural check confirms 10 segments / 9 unique / 3 restored; no runtime change. Add optional `TRANS_PHASE6_COLLECT=1` diagnostic run collecting legacy failures across both fresh theme environments without suppressing a nonzero exit; setup/worker fixtures remain fail-fast per theme. Shared DB suite failures may cascade in diagnostic mode. Docker rerun still required.

- Phase 6 full diagnostic matrix (18/12/2026): both themes passed worker fixtures, HTTP health, M1, API, API02, quality, queue, M2, M3, M3.S, canonical links, M4 and image-alt (11 common legacy suites), child chrome also passed. Parent chrome CTA VI equality failed; both link-sync tests aborted with missing `$wpdb` under WP-CLI eval scope; both term tests stopped at VI unchanged. Fixed the fixtures, not production runtime: load the Polylang string catalog as well as curlang, modify CTA values under VI and assert exact VI values before/after EN rendering with diagnostics; declare global `$wpdb` before the link closure; compare the raw persisted source term fields/language/SEO before and after translation (not the pre-insert string). Local actual WordPress KSES test confirmed `<p>` removed and `<strong>` retained before translation. PHP lint and whitespace pass; Docker rerun required for all three failing suites, including CTA diagnosis confirmation and link/term paths not reached in the previous run.

- Phase 6 next full matrix (18/12/2026): 25/28 legacy suite executions passed, including link-sync on both themes and child chrome. Parent CTA failures identified Polylang preservation of old EN option strings on source updates; unlike the earlier test-only fixes, `ThemeChromeLabels` now reads the original source theme mod with scoped PLL_MO catalogue suspension/restoration and resolves current VI CTA destinations, including external URLs. This makes Trans authoritative for its managed CTA destinations rather than independent historical Polylang EN URL overrides; no theme/source options or translation strings are changed. Standalone CTA regression 11/11 (mock option-translation boundary, real integration still required). Both term suites reached stale-source rejection and exposed an incorrect fixture invocation: `run(id)` claims direct_pending only. Test now confirms that path cannot claim pending, checks fixture is next and worker enabled, calls background `run()`, and asserts failed/source_or_target_changed with unchanged target. No term runtime changes. PHP lint/diff checks passed; rerun full Docker acceptance before release.

- **Phase 6 isolated integration acceptance: PASS (18/12/2026).** User-run full Docker diagnostic matrix finished `parent=0 child=0`: all 28/28 legacy suite executions and dedicated worker/migration/HTTP fixtures passed. Both CTA regressions, link-sync and taxonomy translation now pass; queued stale term fails with `source_or_target_changed` and preserves the target. Anonymous draft HTTP protection (404), published EN positive control (200), cold/warm cache, crash recovery (SIGKILL 137), claim exclusion/fencing, concurrent direct translation, pause/resume and CLI idle consumption confirmed for both fresh themes. This supersedes the pending/failed historical Phase 6 entries above. Close the isolated mocked integration gate for the tested snapshot; do not declare general production readiness. Next: controlled real-provider staging, independent production scheduler, guest frontend/SEO/mobile and site-specific theme checks, performance/backup/restore and small pilot before broad rollout. Result recorded from user-supplied host log; no extra runtime change or version bump in this follow-up.

## Phase 7 — Translation Quality & Context Engine (0.5.2)

### Implemented

- Shared versioned translation/review prompts, role-aware instructions, bounded document context (source title, excerpt, headings, introductory sentences), and paragraph reference context while preserving the existing reversible sentence/HTML/shortcode segmentation.
- Optional **read-only** Rank Math source context (enabled by default): focus keywords, SEO title and description. First keyword is primary; deduplicate and resolve ordered keywords once before content chunks. Approved exact glossary matches do not need a model request. Pass consistent equivalents to each content chunk; store editor-only keyword suggestions in `_trans_usage`. Post Rank Math fields remain manually controlled. Existing term SEO translation uses the same context.
- Standard profile by default; optional High Quality adds one bilingual AI review per uncached valid chunk. All HTTP attempts continue through the existing claim/budget gates; usage includes keyword and review requests. No review if structural validation already fails. Both profiles fail closed on invalid final output.
- Cache identity includes provider endpoint/model, prompt fingerprint, quality profile, document context and paragraph reference. Existing cache rows remain intact but old keys are not reused. Existing job fingerprint/policy remains unchanged: do not invalidate pending jobs or published content just because the prompt changed.
- Advisory checks (not hard failures) for unchanged long likely-Vietnamese segments, standalone integer differences and keyword/glossary consistency. Editor renders quality warnings separately. No automatic post publication, no source/target Rank Math post writes, no migration or site-specific configuration.
- Batch estimates include media, keyword and context overhead, and High Quality review approximation. Actual token accounting remains authoritative.

### Verification and remaining scope

- Offline: `php tests/translation-context-runner.php` (mocked HTTP/storage with real translator, prompts, cache keys and parser), `php tests/translation-structure-runner.php`; production matrix includes the offline context runner and real WP queue test in `api02-runner.php`.
- Run the isolated parent/child production matrix before release; prior Phase 6 28/28 result does not validate Phase 7. Compare the same source/model with old/new prompts using a small explicitly authorized real-provider sample before enabling High Quality broadly.
- Keep existing per-site glossary text import/export workflow; shared multi-site glossary profiles and semantic/linguistic scoring beyond current advisory checks are follow-up work. Optional post SEO writes remain intentionally deferred. No automatic retranslation of existing published content.

### Phase 7 isolated acceptance — PASS (18/12/2026)

- Reviewed the user-supplied host log from `TRANS_PHASE6_COLLECT=1 bash tests/production/run.sh all`: `Matrix exit status: parent=0 child=0`. All 14 integration suites on each theme (28/28) and the new standalone context runner on each PHP 8.3 container (2/2) completed. Both isolated fixture runs reached their final PASS marker and removed their project resources.
- On both parent Flatsome and the minimal child, API02 explicitly verified Phase 7 Rank Math context in the real queue worker and saved the keyword suggestion without writing source or target post Rank Math SEO. The offline runner verified context-aware cache invalidation, exact glossary reuse, bounded High Quality review, and fail-closed review output. Worker crash/recovery and existing regression gates also passed.
- This closes the isolated mocked integration gate for the tested 0.5.2 snapshot, **not real-provider linguistic acceptance or broad production release approval**. Next: an authorized controlled old/new prompt comparison with the same source and model, review of accuracy/fluency/terminology and actual request/token usage, guest rendering/SEO, and a small production-like pilot. Recorded from the supplied log only; no runtime edits, API calls or production content mutations in this follow-up.

### Queue: recreate a permanently deleted English target
- When a completed translation/proposal snapshot has no remaining target post, no Polylang EN mapping and no recoverable run artifact, manual enqueue (including missing-list bulk selection), history retry and direct execution can reuse the snapshot with a fresh run identity. Existing attempts/error logs remain; the recreated execution uses the current requester and queue/batch context. A trashed or ambiguous target is not replaced.
- Queue history displays “Bản Anh đã bị xóa” and “Tạo lại bản Anh” when eligible. Regression coverage in `tests/queue-runner.php` exercises trash, permanent deletion, group enqueue, duplicate submission, history retry and direct execution.

### 0.5.3 — shared API pacing (staging)
- Per-site uncached DB state and short advisory lock for rolling 60-second admissions; default 30 RPM and 1.5s spacing; configurable/disableable. No lock held during HTTP or sleep. 429 persists shared cooldown from Retry-After (up to 24h) and bounded fallback 60–480s. Enabled mode stops immediate 429 HTTP retries; normal cacheable queued create defers; long local pacing returns rate_wait, direct/fresh paths may need explicit retry. No cross-site quota coordination or token limiter. No schema migration. Offline regression tests; real concurrent MariaDB/WordPress and provider staging acceptance pending.

### 0.5.4 RC — GitHub Releases

- Updater WordPress qua Update URI, cache GitHub 12h/backoff lỗi, chọn production hoặc RC, xác minh digest SHA-256 và kích thước trước khi giải nén; cập nhật thủ công sau khi pause/drain worker. Build allowlist và workflow mẫu trong docs; cần nghiệm thu live upgrade trước stable.

- 0.5.4-rc.2: Link resolver nhận diện HTTP/HTTPS cùng hostname ở cổng web mặc định, bảo toàn HTTPS của link nguồn; giữ kiểm tra origin nghiêm ngặt cho HTTP probe và canonical. Rà soát lại chỉ mục trên site đã nâng cấp.
