# Hướng dẫn SEO: Làm bản tiếng Anh (Header / Footer / Trang / Bài)

**Đối tượng:** team SEO (không cần biết code)  
**Site mẫu đã kiểm:** `http://localhost:8080/` (VI) và `http://localhost:8080/en/` (EN)  
**Ngày xác minh:** 17/12/2026  
**Công cụ:** WordPress + Polylang Free + Flatsome + plugin **Trans**

> Mục tiêu: khách vào `/en/` thấy **menu (header)**, **footer**, **trang/bài** bằng tiếng Anh (hoặc đúng link Anh khi đã có bản dịch).  
> Trang `/` (tiếng Việt) **không được đổi**.

---

## 0. Đọc nhanh: cái gì do đâu?

| Phần trên web | Nơi quản lý | Làm thế nào ra tiếng Anh? |
|---|---|---|
| Menu trên (Trang chủ, Thể thao, Casino…) | **Giao diện → Menu** + trang **Trans Menu & Footer** | Tạo menu EN bằng Trans, gán vị trí EN |
| Nút đỏ **ĐĂNG KÝ / ĐĂNG NHẬP** trên header | **Flatsome → Theme Options → Header** (nút 1 & 2) | **Chưa tự dịch theo ngôn ngữ** → chỉnh tay / ghi chú bên dưới |
| Footer xanh (SẢN PHẨM HOT, HƯỚNG DẪN…) | **UX Blocks** + Theme Options `footer` | Tạo block EN bằng Trans → **Xuất bản** |
| Nội dung trang / bài | **Trang** / **Bài viết** | Nút Trans **Tạo bản tiếng Anh** → sửa SEO tay → Xuất bản |
| Title / Meta Rank Math bản Anh | Màn sửa bản Anh | **SEO chỉ làm tay** trên bản Anh (Trans không dịch Rank Math) |

---

## 1. Chuẩn bị (1 lần)

1. Đăng nhập Admin WordPress (tài khoản có quyền quản trị / biên tập).
2. Agnes/API Trans đã cấu hình (Settings → Trans). Nếu chưa, báo kỹ thuật — không bấm Bulk live.
3. Mở sẵn 2 tab kiểm tra (đăng xuất hoặc cửa sổ ẩn danh để xem như khách):
   - VI: `http://localhost:8080/`
   - EN: `http://localhost:8080/en/`

### Checklist “trước khi làm”

- [ ] `/` vẫn tiếng Việt (menu + footer)
- [ ] Biết menu nguồn VI tên gì (thường là `main`)
- [ ] Biết footer đang dùng UX Block (Theme Options → Footer → Custom Block / slug `footer`)

---

## 2. Menu header (thanh điều hướng) → tiếng Anh

### 2.1. Kết quả cần thấy

**Trước (VI)** — menu: Trang chủ, Thể thao, Casino…

![Menu tiếng Việt](images/03-vi-header-nav.png)

**Sau (EN)** — menu: Home, Sports, Casino, Cockfighting, Fish Table, News…

![Menu tiếng Anh](images/05-en-header-nav.png)

> Trên staging đã xác minh: menu EN gán vị trí `primary` + `primary_mobile`.  
> Home EN trỏ `http://localhost:8080/en/`.

### 2.2. Các bước làm

1. Vào **Cài đặt → Trans Menu & Footer**  
   (hoặc **Cài đặt → Trans** → nút *Tạo menu / footer tiếng Anh*).

![Trang Trans Menu & Footer](images/07-admin-trans-chrome.png)

2. Mục **1. Menu theo ngôn ngữ**:
   - **Menu Việt nguồn:** chọn menu đang dùng trên site (vd. `main`).
   - **Vị trí gán EN:** tick tối thiểu:
     - `Menu chính` (`primary`)
     - `Menu chính - Di động` (`primary_mobile`)
3. Bấm **Xem trước nhãn & đích liên kết**.
4. Đọc bảng xem trước:
   - Cột **Nhãn EN**: bản dịch dự kiến.
   - Cột **Đích sau remap**: URL sau khi gắn bản Anh.
   - Dòng đỏ *“chưa có bản Anh công khai; giữ link Việt”* = trang/danh mục đó **chưa có bản EN publish** → menu vẫn trỏ link VI (đúng, an toàn). SEO cần **dịch & xuất bản trang/danh mục đó** rồi chạy lại menu nếu muốn link EN.
5. Tick **Gán vào vị trí EN** → bấm **Tạo / cập nhật menu tiếng Anh**.
6. Chạy lại lần 2: **không** được nhân đôi menu (cập nhật menu EN đã có).

### 2.3. Xác minh menu (bắt buộc)

| Bước | Làm gì | Đạt khi |
|---|---|---|
| A | Mở ẩn danh `http://localhost:8080/` | Menu vẫn tiếng Việt (Trang chủ…) |
| B | Mở ẩn danh `http://localhost:8080/en/` | Menu tiếng Anh (Home…) |
| C | Bấm **Home** trên `/en/` | Ở lại `/en/` (không về `/`) |
| D | Thu nhỏ màn hình / DevTools mobile | Menu mobile cũng tiếng Anh |
| E | Mục chưa có bản Anh | Vẫn hiện, click ra trang VI (hoặc URL VI) — **không** 404 / không lộ nháp |

Nếu `/en/` **không có mục menu nào**: báo kỹ thuật — thường do chưa gán vị trí EN (Polylang để trống location EN).

---

## 3. Footer → tiếng Anh

### 3.1. Kết quả cần thấy

**Trước (VI)** — `SẢN PHẨM HOT`, `HƯỚNG DẪN`…

![Footer tiếng Việt](images/04-vi-footer.png)

**Sau (EN, đã xuất bản)** — `POPULAR PRODUCTS`, `GUIDE`, `INFORMATION`…

![Footer tiếng Anh](images/06-en-footer.png)

### 3.2. Các bước làm

1. Cùng trang **Cài đặt → Trans Menu & Footer**.
2. Mục **2. Footer Flatsome**:
   - Kiểm tra dòng **Theme Options footer_block** (vd. `footer`).
   - **UX Block nguồn** = block VI.
   - **UX Block Anh** = chưa có / nháp / đã xuất bản.
3. Bấm **Tạo footer tiếng Anh**.
   - Nếu đã có bản Anh: Trans **dùng lại**, không tạo trùng.
4. Vào **UX Blocks** (menu trái) → mở bản Anh vừa tạo.
5. Rà nội dung, link, ảnh/CTA.
6. **Xuất bản** bản Anh.

> Quan trọng: khi bản Anh còn **Nháp**, khách vào `/en/` **vẫn thấy footer Việt**. Chỉ sau **Xuất bản** mới đổi sang footer Anh.  
> Trang `/` luôn giữ footer Việt.

### 3.3. Xác minh footer (bắt buộc)

| Bước | Làm gì | Đạt khi |
|---|---|---|
| A | Bản Anh còn Nháp + ẩn danh `/en/` | Footer vẫn tiếng Việt |
| B | Xuất bản block EN + F5 (purge cache nếu có LiteSpeed) | Footer `/en/` tiếng Anh |
| C | Ẩn danh `/` | Footer vẫn tiếng Việt |
| D | So layout desktop/mobile | Cột, logo, CTA không vỡ |

**Staging đã xác minh (17/12/2026):** block VI `#10` (`footer`) → block EN `#701` (`footer-2`, publish) → guest `/en/` hiện `POPULAR PRODUCTS`.

---

## 4. Trang và bài viết → tiếng Anh (giống quy trình SEO quen thuộc)

### 4.1. Tạo bản Anh

1. Vào **Trang** (hoặc **Bài viết**).
2. Lọc **Tiếng Việt** (tab Polylang).
3. Hover chuột vào trang nguồn → bấm **Tạo bản tiếng Anh** (plugin Trans).  
   Nếu đã có bản Anh: **Mở bản tiếng Anh** / **Tạo đề xuất cập nhật bản Anh**.

![Danh sách trang VI](images/08-admin-pages-list.png)

4. Đợi job xong (thường vài giây–vài phút). Bản Anh mặc định là **Nháp**.
5. Mở bản Anh → kiểm tra nội dung, heading, CTA, shortcode Flatsome.
6. **Rank Math trên bản Anh:** nhập Title / Description / Focus keyword **bằng tay** (Trans không ghi SEO).
7. **Xuất bản** khi sẵn sàng. Khách chỉ thấy bản publish; nháp không lộ qua `/en/…`.

### 4.2. Xác minh trang/bài

| Bước | Đạt khi |
|---|---|
| URL EN mở được khi đã publish | Có hreflang / chuyển ngôn ngữ đúng |
| Rank Math title tay | Không bị Trans ghi đè sau “Áp dụng đề xuất” |
| UX Block trong trang | Có bản Anh hoặc cảnh báo “thiếu UX Block Anh” trên danh sách |
| Nháp EN | Guest không đọc được URL nháp |

---

## 5. Thứ tự làm việc đề xuất cho SEO (tránh làm lại)

```text
1) Dịch & xuất bản các Trang/Bài/Danh mục quan trọng (Home, trang menu trỏ tới…)
2) Tạo / cập nhật Menu EN (Trans Menu & Footer) → gán primary + primary_mobile
3) Tạo Footer EN → Xuất bản UX Block Anh
4) Kiểm tra ẩn danh / và /en/ (desktop + mobile)
5) SEO tay Rank Math trên từng bản Anh
6) Purge cache (LiteSpeed) nếu thấy nội dung cũ
```

Lý do: menu chỉ gắn link EN khi trang/danh mục **đã có bản Anh publish**. Làm menu trước khi có trang EN → nhiều dòng “giữ link Việt” (đúng nhưng chưa đẹp).

---

## 6. Việc Trans chưa tự làm (SEO cần biết / chỉnh tay)

| Hạng mục | Hiện trạng trên staging | Gợi ý |
|---|---|---|
| Nút header **ĐĂNG KÝ + 58k** / **ĐĂNG NHẬP** | Theme Options `header_button_1` / `header_button_2` (VI giữ nguyên) | **Trans Menu & Footer → mục 4**: điền nhãn EN (`Sign Up + 58K` / `Log In`). Chỉ đổi khi khách ở `/en/`. |
| Tiêu đề Easy TOC **MỤC LỤC** | Option Easy TOC `heading_text` | Cùng mục 4: nhãn EN `Table of Contents` (hoặc chỉnh tay). |
| Caption ảnh còn VI trên bài EN | Shortcode `[caption]…[/caption]` trong nội dung | Tạo đề xuất cập nhật / chỉnh caption sau diff — **không** dịch lại cả bài; **không** sửa Media Library |
| Trang/danh mục chưa dịch | Menu EN vẫn hiện nhưng link VI | Dịch + xuất bản rồi sync lại menu |
| Widget / chữ tĩnh ngoài UX Block footer | Ngoài phạm vi Trans footer | Chỉnh tay nếu còn sót |
| SEO Rank Math | Không qua AI | Làm tay trên bản Anh |
| Bulk dịch hàng loạt live | Đang **khóa** | Không dùng cho đợt này |

---

## 7. Checklist bàn giao nhanh (in / copy)

**Menu**

- [ ] `/` menu VI bình thường  
- [ ] `/en/` có đủ mục menu (desktop + mobile)  
- [ ] Home → `/en/`  
- [ ] Không nhân đôi menu khi chạy lại Trans  

**Footer**

- [ ] `/` footer VI  
- [ ] Footer EN đang Nháp → `/en/` vẫn footer VI  
- [ ] Footer EN Xuất bản → `/en/` footer Anh  
- [ ] Layout không vỡ  

**Trang / Bài**

- [ ] Bản Anh tạo từ Trans  
- [ ] Rank Math tay trên bản Anh  
- [ ] Chỉ publish khi nội dung + SEO ổn  
- [ ] Guest không thấy nháp  

**Cache**

- [ ] Purge LiteSpeed / hard refresh sau khi xuất bản  

---

## 8. Ảnh mẫu đã chụp từ staging

Thư mục: `Trans/docs/seo-en-chrome/images/`

| File | Nội dung |
|---|---|
| `01-vi-home-header.png` | Trang chủ VI (viewport) |
| `02-en-home-header.png` | Trang chủ EN (viewport) |
| `03-vi-header-nav.png` | Menu VI |
| `04-vi-footer.png` | Footer VI |
| `05-en-header-nav.png` | Menu EN |
| `06-en-footer.png` | Footer EN (đã publish) |
| `07-admin-trans-chrome.png` | Admin Trans Menu & Footer |
| `08-admin-pages-list.png` | Danh sách Trang (Polylang / SEO) |

---

## 9. Liên hệ kỹ thuật khi lệch checklist

Gửi kèm:

1. URL đang xem (`/` hay `/en/`)  
2. Ảnh chụp header + footer  
3. Menu EN đã gán chưa (Giao diện → Menu / hoặc trang Trans)  
4. UX Block footer Anh: ID + trạng thái (Nháp / Đã xuất bản)  
5. Đã purge cache chưa  

**Không** sửa file theme Flatsome / Polylang / WordPress core. Mọi thao tác SEO đi qua Admin + Trans như trên.
