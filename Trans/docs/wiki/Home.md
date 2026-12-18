# Hướng dẫn triển khai website tiếng Anh với Polylang + Trans

**Tác giả:** [Thạch Thần Thánh](https://t.me/xie_shi) · **Cập nhật:** 18/12/2026 · **Trans:** 0.5.5

**Dành cho:** quản trị viên WordPress và team SEO. Áp dụng cho Flatsome (theme gốc hoặc child theme), Classic Editor, UX Builder, Rank Math nếu có.

**Mục tiêu:** giữ nguyên website tiếng Việt tại `/`, bổ sung website tiếng Anh tại `/en/`, bao gồm nội dung, danh mục/thẻ, header, footer, menu, nhãn giao diện, SEO và link nội bộ.

🔴 **Mũi tên → / khung đỏ** đánh dấu các trường hoặc nút cần thao tác. Ảnh là minh họa từ site test, một số tên nút và bố cục có thể khác ở bản mới; làm theo tên nút trong hướng dẫn. Không sao chép ID, slug, tên menu hay URL của site mẫu sang website khác.

## 1. Chuẩn bị

- Sao lưu database và mã nguồn trước khi triển khai, ưu tiên thử trên staging.
- WordPress 6.8 trở lên, PHP 8.3 trở lên (yêu cầu của Trans 0.5.5).
- Có quyền quản trị. Giữ nguyên theme, plugin và cấu trúc permalink của website đang hoạt động. Ghi lại URL trang chủ và vài bài VI để đối chiếu.
- Chuẩn bị bộ cài Trans mới nhất (ZIP plugin chuẩn, thư mục `Trans/` chứa `trans.php` và các thư mục runtime `includes/`, `assets/`), Base URL, API key, model AI tương thích Chat Completions và JSON mode.

## 2. Cài đặt Polylang (làm trước Trans)

### 2.1. Cài và chọn ngôn ngữ

Vào **Plugin → Cài plugin mới** → tìm **Polylang** (bản miễn phí) → **Cài đặt → Kích hoạt**.

Trong Setup Wizard (trình hướng dẫn cài đặt):

| Màn hình / trường cần chọn | Giá trị cần nhập hoặc click |
|---|---|
| **Languages – Select a language to be added** | 🔴 Chọn **Tiếng Việt – vi** → **Add new language** trước tiên. |
| Thêm ngôn ngữ thứ hai | 🔴 Chọn **English (United States) – en_US** → **Add new language**. |
| Default language (ngôn ngữ mặc định) | ⭐ **Tiếng Việt**, mã URL `vi`. English có mã URL `en` (locale `en_US`, không phải slug `en_US`). |
| Media – **Allow Polylang to translate media** | 🔴 **Tắt** nếu dùng chung thư viện ảnh VI/EN với Trans; không tạo bản media riêng. |
| Content – **Choose the language to be assigned** | 🔴 Chọn **Tiếng Việt** cho nội dung gốc hiện chưa gán ngôn ngữ; không chọn English. |
| Homepage (nếu dùng trang chủ tĩnh) | Xem lưu ý ngay dưới, sau đó hoàn thành Wizard. |

> **Lưu ý về trang chủ:** Wizard của Polylang có thể tự tạo và xuất bản trang EN rỗng (đã liên kết VI nhưng chưa dịch nội dung). Nếu có, vào danh sách **Trang**, kiểm tra chính xác trang Anh và dùng **Tạo đề xuất cập nhật bản Anh** của Trans từ trang VI ở bước 5, sau đó duyệt đề xuất. Không tạo thêm trang Home trùng, không xóa trang Anh đã có nội dung hữu ích. Trong lúc chưa hoàn thiện, chưa quảng bá URL EN.

Nếu Polylang đã được cài trước đó, không cần chạy lại Wizard. Vào **Languages → Languages** kiểm tra chỉ có các ngôn ngữ cần dùng, ngôi sao mặc định ở VI; kiểm tra bài, trang, danh mục và UX Block gốc đều mang ngôn ngữ VI. Không gán lại hàng loạt nội dung đã có ngôn ngữ đúng. Nếu phát hiện toàn bộ nội dung gốc bị gán nhầm EN, dừng dịch và kiểm tra mapping trước khi sửa; không xóa ngôn ngữ để làm lại.

### 2.2. Thiết lập đường dẫn EN và UX Block

Vào **Languages → Settings → URL modifications → Settings**.

| Tùy chọn | Thiết lập cho cấu trúc `/en/` |
|---|---|
| The language is set from the directory name in pretty permalinks | 🔴 Chọn (ngôn ngữ theo thư mục). |
| Hide URL language information for default language | 🔴 Bật để VI không có `/vi/`. |
| Remove `/language/` in pretty permalinks | 🔴 Chọn để EN là `/en/`, không phải `/language/en/`. |
| The front page URL contains the language code instead of the page name or page id | 🔴 Bật nếu tùy chọn hiện ra và site có trang chủ tĩnh. |

→ **Save Changes**. Với website đã có cấu hình đa ngôn ngữ/URL khác, không tự thay đổi trên production; báo kỹ thuật kiểm tra SEO trước.

- **Languages → Settings → Custom post types and Taxonomies**: bật **UX Blocks** (`blocks`) và danh mục UX Block nếu hiện và đang sử dụng → **Save Changes**. Không bật mọi loại nội dung tùy tiện.
- Để `/` luôn là bản VI, nên tắt **Detect browser language** nếu đang bật và không có yêu cầu chuyển ngôn ngữ theo trình duyệt.
- **Cài đặt → Đường dẫn cố định**: kiểm tra cấu trúc hiện tại là permalink đẹp. Giữ cấu trúc cũ, không đổi slug/danh mục VI. Nếu EN bị 404, nhờ kỹ thuật kiểm tra rewrite/permalink; có thể lưu lại cấu hình hiện có để làm mới rules.
- **Cài đặt → Đọc**: giữ nguyên trang chủ VI đang dùng. Polylang chọn trang chủ EN dựa trên cặp bản dịch, không đổi trang chủ chung sang trang Anh.

**Kiểm tra:** mở tab ẩn danh, URL `/` vẫn hiển thị website Việt. Với trang chủ EN, chỉ coi là hoàn thành khi bản dịch Home đã có nội dung và được xuất bản.

## 3. Cài đặt và cấu hình Trans

### 3.1. Cài plugin

**Plugin → Cài plugin mới → Tải plugin lên** → 🔴 chọn file ZIP Trans → **Cài đặt ngay → Kích hoạt plugin**.
Nếu đang nâng cấp Trans, dùng gói đúng phiên bản và chọn thay thế phiên bản cũ sau khi sao lưu. Không xóa plugin để cài lại nếu chưa biết tác động đến dữ liệu.

### 3.2. Kết nối AI

Vào **Cài đặt → Trans** (`/wp-admin/options-general.php?page=trans`). Nút **Tài liệu** ở đầu trang mở Wiki chính thức trong tab mới.

| Mục | Giá trị / thao tác |
|---|---|
| **Ngôn ngữ và môi trường** | Kiểm tra Tiếng Việt → English, Polylang/UX Blocks sẵn sàng. |
| 🔴 **Base URL** | Địa chỉ API do nhà cung cấp cấp, ví dụ dạng `https://api.example.com/v1` (ví dụ minh họa, không nhập nguyên). Dùng HTTPS công khai mà Trans chấp nhận; không thêm `/chat/completions` thủ công. |
| 🔴 **API key** | Nhập key được cấp. Nếu đổi host, kiểm tra host chính xác và xác nhận gửi key. Không dùng key thật trong ảnh chụp/tài liệu. |
| 🔴 **Model** | Nhập tên model chính xác. Hoặc lưu Base URL + key trước, bấm **Tải danh sách model** → chọn model → lưu lại. |
| **Glossary** (tùy chọn) | Mỗi dòng một thuật ngữ: `cụm từ nguồn => bản dịch`; dùng `Tên thương hiệu => =` nếu phải giữ nguyên. |
| **Dùng Rank Math làm ngữ cảnh dịch** | Nên bật (mặc định bật). AI dùng SEO nguồn, từ khóa chính/phụ để đồng nhất bản dịch; chỉ đọc, không tự ghi SEO đích. |
| **Chế độ dịch** | **Standard** mặc định; chọn **High Quality** nếu cần thêm lượt AI rà soát, chấp nhận tốn thêm thời gian/token. |

**Giới hạn tốc độ API:** mặc định bật, 30 request/phút, khoảng cách tối thiểu 1,5 giây. Khi có HTTP 429, hệ thống tạm nghỉ chung theo Retry-After và backoff. Giảm RPM nếu provider vẫn giới hạn; nhiều site dùng cùng key cần điều phối chung bên ngoài Trans.

🔴 Bấm **Lưu cấu hình → Kiểm tra kết nối**. Chỉ bắt đầu dịch khi kết nối thành công. Hai nút kiểm tra và tải model dùng cấu hình **đã lưu**; thay đổi chưa lưu không có hiệu lực.

> **Lưu ý:** cấu hình chất lượng/glossary có thể làm thay đổi cache. Không thay đổi provider/model/glossary khi còn job đang chờ hoặc đang chạy; nếu job báo cấu hình thay đổi, xử lý rồi thử lại.

## 4. Dịch danh mục và thẻ trước

Vào **Trans → Hàng đợi dịch → Danh mục & thẻ**. Thực hiện trước bài viết để Trans có thể gán đúng danh mục EN cho bài Anh.

1. 🔴 Chọn loại **Danh mục**, **Thẻ** hoặc **Danh mục UX Block** (nếu được hỗ trợ).
2. Kiểm tra cột **Bản Anh / liên kết**. Chưa có EN thì giữ **Tạo bản Anh mới**. Nếu đã có EN nhưng chưa ghép nguồn, chọn đúng bản Anh hiện có; không ghép theo tên gần giống nếu chưa kiểm tra.
3. Tick các mục → **Xếp mục đã chọn vào hàng đợi**. Từng dòng có **Xếp dịch / Xếp dịch lại**; **Dịch ngay** chạy trực tiếp, không chờ worker.
4. Khi đã dịch, mở bản Anh để kiểm tra tên, slug, mô tả dài, tiêu đề trong mô tả, caption, alt và link. Với danh mục cha/con, nên dịch cha trước; kiểm tra đúng phân cấp. Nếu Rank Math có trường SEO riêng cho danh mục/thẻ, rà và nhập SEO tiếng Anh tại màn sửa taxonomy.
5. Lặp lại với thẻ và taxonomy UX Block cần dùng. Kiểm tra mục **Danh mục chưa gán ngôn ngữ**: chỉ bấm **Gán tiếng Việt** nếu đã xác nhận là nguồn VI.

**Lưu ý:** danh mục/thẻ không có bước xuất bản nháp như bài viết; khi dịch thành công, dữ liệu EN được lưu và có thể hiển thị ngay. Dịch lại cập nhật bản Anh hiện có, giữ slug của bản Anh đã tồn tại. Nếu mô tả VI rỗng nhưng EN có nội dung, kiểm tra lại trước khi dịch.

## 5. Dịch trang, bài viết, UX Block

### 5.1. Dịch nhiều mục qua hàng đợi

Vào **Trans → Hàng đợi dịch → Chưa có bản Anh**.

![Khung đỏ: tab, bộ lọc và ô chọn nội dung](https://github.com/trailanglc/trans/blob/main/Trans/docs/seo-en-chrome/images/annotated/04-chua-co-ban-anh.png?raw=true)

1. 🔴 Lọc loại **Trang / Bài viết / UX Block / Tất cả**, tìm theo tiêu đề nếu cần.
2. 🔴 Tick nội dung cần dịch hoặc **Chọn trang này**. Ưu tiên UX Block được tham chiếu trong trang, trang chủ và các trang quan trọng trước.
3. Thanh thao tác hiện khi đã chọn; kiểm tra số chỗ còn trống (mặc định giới hạn chờ 20 job) → **Xếp X mục vào hàng đợi**. Chọn vừa số chỗ, không bấm liên tục.
4. Vào tab **Hàng đợi**. Kiểm tra worker đang bật. Theo dõi lịch sử, bấm **Làm mới** nếu cần; không phải để Admin mở liên tục để worker chạy.

![Khung đỏ: lịch sử, trạng thái và thao tác](https://github.com/trailanglc/trans/blob/main/Trans/docs/seo-en-chrome/images/annotated/05-lich-su.png?raw=true)

| Trạng thái / thao tác | Cần làm |
|---|---|
| Đang chờ / Đang chạy | Chờ xử lý. Có thể **Hủy** job đang chờ; không hủy cưỡng bức job đang chạy. |
| Đã tạo bản nháp | **Mở bản Anh**, rà nội dung rồi xuất bản. |
| Đã xuất bản | Đã có bản EN công khai, không cần xuất bản lại. |
| Thất bại | Đọc lý do, **Xem nhật ký** (hoặc Trans → Nhật ký lỗi) và **Thử lại** sau khi xử lý. |
| Bản dịch chưa vừa ý | **Dịch lại** → tạo đề xuất → rà và áp dụng. |
| Bản Anh đã bị xóa hẳn | **Tạo lại bản Anh** hoặc chọn lại từ tab Chưa có bản Anh khi đủ điều kiện. |
| Bản Anh trong thùng rác / mapping lỗi | Khôi phục hoặc kiểm tra mapping. Chỉ xóa hẳn nếu chắc chắn không cần nội dung cũ. |

### 5.2. Dịch từng bài hoặc cập nhật bản Anh

Vào **Trang / Bài viết / UX Blocks** → lọc nội dung VI (Polylang), rê chuột lên tiêu đề:

- 🔴 Chọn **Dịch ngay sang tiếng Anh** để chạy trực tiếp và tạo nháp; chờ kết quả, không phụ thuộc công tắc worker. Không tải lại trang khi đang dịch.
- Nếu đã có bản Anh (kể cả trang Home rỗng do Wizard tạo), chọn **Tạo đề xuất cập nhật bản Anh** từ nguồn VI hoặc **Dịch lại** trong lịch sử → mở bản Anh → kiểm tra diff → **Áp dụng đề xuất** hoặc **Bỏ đề xuất**.

Áp dụng đề xuất có thể ghi đè tiêu đề, excerpt và nội dung đã sửa tay; vẫn giữ ID, slug, URL, trạng thái xuất bản và SEO Rank Math tự nhập. Không áp dụng nếu diff chưa đạt.

### 5.3. Rà nội dung và SEO trước khi xuất bản

- Mở bản Anh, xác nhận **Languages** (Polylang) = English, mục **Translations** liên kết đúng bản tiếng Việt. Với Home, xác nhận đúng cặp trang chủ.
- Rà H1/H2, văn phong, đoạn còn tiếng Việt, placeholder/shortcode UX Builder, bảng, caption, alt, hình đại diện, link và các UX Block phụ thuộc. Không chấp nhận nội dung chỉ có tiền tố `EN:` thay vì dịch. Tên thương hiệu, email, hashtag, đoạn vốn tiếng Anh có thể giữ nguyên.
- Kiểm tra danh mục/thẻ EN đã gán đúng. Nếu đã dịch bài trước taxonomy, rà lại và sửa danh mục của bài Anh nếu cần.
- Trong **Rank Math SEO** bản Anh, kiểm tra/điền **Focus keyword, SEO Title, Meta Description**, slug và các trường SEO/social cần thiết. Dù bật ngữ cảnh Rank Math ở bước 3, Trans không tự ghi SEO đích. Không sao chép máy móc SEO Việt.
- 🔴 Bấm **Xuất bản** cho nháp đạt yêu cầu; xem bản EN với tư cách khách. Kiểm tra URL không lỗi, đúng ngôn ngữ và bản VI vẫn giữ nguyên.

**Ảnh:** Trans hỗ trợ dịch alt/caption trong nội dung và alt theo ngữ cảnh bản Anh; không dịch chữ nằm trong ảnh/video, không sửa alt VI toàn thư viện. Nếu banner/ảnh còn chữ Việt, chuẩn bị ảnh Anh riêng khi cần.

## 6. Tạo menu tiếng Anh (header và menu chân trang)

Làm sau khi trang chủ, các trang và danh mục đích quan trọng đã dịch và công khai.

**Cài đặt → Trans Menu & Footer → Menu**.

![Khung đỏ: chọn menu Việt, vị trí gán, nút xem trước](https://github.com/trailanglc/trans/blob/main/Trans/docs/seo-en-chrome/images/annotated/06-menu.png?raw=true)

1. 🔴 Chọn menu Việt nguồn thật đang sử dụng (kiểm tra tại **Giao diện → Menu**).
2. 🔴 Tick đúng vị trí EN: **Menu chính**, **Menu di động** (nếu dùng). Nếu menu cha, menu phụ, top bar, footer menu khác nguồn, thực hiện riêng từng menu/vị trí. Không gán nhầm menu.
3. **Xem trước menu** → rà **Nhãn Anh, Đích EN, Trạng thái**. Nếu thiếu bản Anh công khai, quay lại dịch và xuất bản đích trước. Không đoán URL bằng cách tự thêm `/en/`.
4. 🔴 Tick **Gán vào vị trí EN** → **Tạo / cập nhật menu tiếng Anh**.
5. Nếu menu EN đã biên tập tay, Trans có thể bỏ qua gán để bảo vệ cấu hình. Kiểm tra vị trí EN ở **Giao diện → Menu → Quản lý vị trí**; chỉnh đúng menu EN, không thay vị trí VI.

Vào tab **Kiểm tra link** → **Làm mới đích link** nếu vừa có thêm bản EN → **Kiểm tra link EN** để phát hiện link sai hoặc redirect về VI. Link ngoài có chủ đích được giữ nguyên.

## 7. Tạo footer tiếng Anh và nhãn giao diện

### 7.1. Footer Flatsome

**Cài đặt → Trans Menu & Footer → Footer**.

![Khung đỏ: nguồn VI, bản EN và nút đồng bộ](https://github.com/trailanglc/trans/blob/main/Trans/docs/seo-en-chrome/images/annotated/07-footer.png?raw=true)

1. Kiểm tra **Nguồn Việt** đúng UX Block footer trong Theme Options. Nếu chưa xác định, kiểm tra Flatsome → Theme Options → Footer.
2. 🔴 Bấm **Tạo footer tiếng Anh**; dịch trực tiếp, không cần worker. Nếu đã có, **Cập nhật / đồng bộ footer tiếng Anh** dùng lại block liên kết, không dịch mới nội dung đã có.
3. Mở footer Anh, kiểm tra bản dịch, link, ảnh và layout. Sau đó 🔴 **Xuất bản footer tiếng Anh** trên thẻ Bản Anh.
4. Nếu cần dịch lại nội dung footer đã có, dùng **Tạo đề xuất cập nhật bản Anh** từ UX Block VI hoặc **Dịch lại** ở lịch sử và duyệt đề xuất.

**Lưu ý:** khi block EN còn nháp, khách EN có thể thấy footer Việt. Nếu site dùng footer template/widget thay vì UX Block, trang này không tạo được footer EN tự động; cấu hình widget theo ngôn ngữ hoặc báo kỹ thuật. Menu footer là phần riêng (bước 6).

### 7.2. Nút header và mục lục

**Cài đặt → Trans Menu & Footer → Nhãn giao diện**.

![Khung đỏ: nhãn EN của Nút 1, Nút 2, tiêu đề mục lục và nút lưu](https://github.com/trailanglc/trans/blob/main/Trans/docs/seo-en-chrome/images/annotated/08-nhan-giao-dien.png?raw=true)

- 🔴 Nhập **Nhãn EN đang chỉnh** cho **Nút 1** và **Nút 2** theo nhãn VI thực tế. Ví dụ Login → Log In; không mặc định nút nào là đăng ký hay đăng nhập.
- 🔴 Tiêu đề mục lục (Easy TOC nếu có): ví dụ **Table of Contents**.
- Có thể bấm **Tạo đề xuất dịch** để điền gợi ý → kiểm tra → 🔴 **Lưu nhãn EN**. Chỉ sau khi lưu mới áp dụng cho khách EN. Nếu gợi ý AI sai (ví dụ dịch Đăng nhập thành Input), sửa lại thủ công trước khi lưu; bản đề xuất chưa lưu không thay đổi giao diện khách.
- Kiểm tra URL từng nút; link nội bộ cần trỏ đúng bản EN công khai, link ngoài giữ đích mong muốn.
- Trans có hỗ trợ một số nhãn frontend phổ biến (Recent Posts, Categories, Related Posts, Read more…), nhưng chuỗi tùy chỉnh của theme/plugin, widget, popup, form… có thể cần xử lý riêng. Rà desktop/mobile.

### 7.3. Chuỗi giao diện còn lại

- **Languages → Translations** (String translations): tìm tên website, tagline, tiêu đề widget và chuỗi theme/plugin đã đăng ký → nhập bản English → lưu. Chỉ dịch những chuỗi cần thay đổi theo ngôn ngữ.
- **Giao diện → Widgets**: nếu widget có lựa chọn ngôn ngữ, cấu hình nội dung riêng cho VI và EN. Với form, popup, thông báo cookie hoặc banner, dùng tùy chọn đa ngôn ngữ của plugin tương ứng; nếu không hỗ trợ, nhờ kỹ thuật bổ sung adapter.
- **Cài đặt → Trans Menu & Footer → Chuyển ngôn ngữ**: mặc định hiện ở cuối trang khi đã cấu hình đủ VI và EN. Chọn Footer, Menu header (có thể chọn vị trí menu chính/mobile), Nút nổi hoặc Chỉ dùng shortcode; chọn danh sách ngang, xổ xuống hoặc mã VI/EN và bật/tắt cờ.
- Muốn tự đặt nút trong UX Block, widget hoặc nội dung, tắt hiển thị tự động và chèn `[trans_language_switcher]`. Có thể tùy chỉnh `[trans_language_switcher style="dropdown" flags="yes"]` hoặc `[trans_language_switcher style="compact" flags="no"]`.
- Plugin ưu tiên nút Polylang trong menu đã render; không cần gắn thêm nếu đã có. Kiểm tra khách ở cả hai ngôn ngữ, desktop/mobile và trang chưa có bản dịch (ngôn ngữ còn thiếu không thể bấm). Xóa cache trang sau khi đổi vị trí, hoặc sau khi xuất bản bản dịch nếu cache chưa cập nhật.

## 8. Đồng bộ link nội bộ sau khi có thêm bản Anh

Không cần mở từng bài sau khi mọi trang đã dịch.

1. Vào **Trans → Link nội bộ** → kiểm tra **Đã bật tự động đồng bộ** (nếu đang tạm dừng, bấm **Bật tự động**).
2. 🔴 **Rà soát toàn bộ** để lấy danh sách link cần xử lý; chờ tác vụ chạy nền.
3. 🔴 **Đồng bộ toàn bộ** để cập nhật link đủ điều kiện; không gọi API dịch. Hệ thống dùng URL EN đã xác nhận qua Polylang, rà cả mô tả danh mục/thẻ được hỗ trợ. Bản 0.5.4 nhận diện link HTTP/HTTPS khác giao thức khi cùng hostname và đúng phạm vi website; không tự đổi link sang tên miền khác.
4. Xem mục cần chú ý và nhật ký: link chưa có EN công khai/không xác định được sẽ giữ nguyên. Dịch hoặc sửa mapping đích, sau đó rà lại.
5. Nếu chỉ cần sửa một bài Anh, mở bài → **Trans: Rà link nội bộ** → chọn link đúng → **Áp dụng link đã chọn**.

Lặp lại **Làm mới đích link** ở tab Kiểm tra link của Menu & Footer khi thay đổi các đích menu. Không sửa link bằng tìm-thay thế hàng loạt theo slug Việt, không đụng link ngoài.

## 9. Checklist nghiệm thu trước khi bàn giao

Mở cửa sổ ẩn danh. Nếu dùng LiteSpeed/cache/CDN, purge cache phù hợp sau khi hoàn tất rồi kiểm tra cả desktop và mobile.

- [ ] `/` và các URL VI cũ vẫn đúng; trang chủ `/en/` có nội dung EN đầy đủ.
- [ ] Bài, trang, UX Block, tên và mô tả danh mục/thẻ cần công khai đã dịch; không còn nháp cần xuất bản.
- [ ] Cặp VI ↔ EN đúng trong Polylang; chuyển ngôn ngữ (nếu có) đi đúng trang tương ứng.
- [ ] Menu desktop/mobile, CTA, footer, mục lục, widget, nút xem thêm, form và popup đều đúng ngôn ngữ; không còn chữ Việt ngoài phần cố ý giữ nguyên.
- [ ] Nhấn thử link menu/CTA/link nội bộ EN: không về VI ngoài ngoại lệ đã duyệt; không 404 hoặc trỏ bản nháp.
- [ ] Alt/caption EN, ảnh có chữ, SEO Rank Math, canonical/hreflang và sitemap (nếu đang sử dụng) phù hợp; kiểm tra không index nháp.
- [ ] Lịch sử dịch không còn job lỗi/chờ bất thường; Link nội bộ không còn mục chưa xử lý ngoài ngoại lệ đã ghi nhận.

### Khi cần hỗ trợ kỹ thuật

| Hiện tượng | Kiểm tra |
|---|---|
| Không thấy mục cần dịch | Ngôn ngữ nguồn VI, UX Block đã bật trong Polylang, quyền tài khoản, bản EN đã có hoặc job đang chờ/lỗi. |
| Job chờ lâu | **Hàng đợi → Bật worker** nếu đang tắt; mở **Tình trạng chạy nền**, bấm **Hẹn lại worker** nếu được đề xuất. Không bấm xếp lại nhiều lần. |
| Worker không chạy khi đóng Admin | Nhờ kỹ thuật thiết lập cron server định kỳ (ví dụ mỗi phút chạy WP-Cron) hoặc WP-CLI `wp trans work --limit=5`. Không tắt WP-Cron nếu chưa có runner thay thế. |
| API lỗi JSON / placeholder / thiếu segment | Mở **Trans → Nhật ký lỗi**; lưu job ID, nội dung lỗi và lần thử. Trans không ghi kết quả không hợp lệ. Không gửi API key hoặc thông tin đăng nhập. |
| EN 404, menu về VI, footer còn VI | Kiểm tra Polylang, trạng thái publish, vị trí menu EN, tab Kiểm tra link, UX Block footer và cache. |
| Bản EN còn nhiều chữ VI hoặc chưa tự nhiên | Kiểm tra nguồn/glossary/model; thử High Quality hoặc tạo lại đề xuất. Rà nội dung trước khi xuất bản; nhãn tĩnh/ảnh/shortcode chưa hỗ trợ cần chỉnh riêng. |

**Phạm vi:** Không sửa file WordPress core, Flatsome hoặc Polylang trực tiếp. Không dùng tính năng Bulk thử nghiệm cũ; dùng Hàng đợi dịch như hướng dẫn. Các bước trên được đối chiếu với mã nguồn Trans và Polylang trong dự án ngày 18/12/2026, chưa phải chứng nhận mọi theme/website đã được nghiệm thu production.
