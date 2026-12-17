# Đặc tả plugin Trans cho WordPress

**Tác giả:** [Thạch Thần Thánh](https://t.me/xie_shi)  
**Ngày:** 16/12/2026  
**Trạng thái:** Đề xuất baseline để triển khai pilot. Các mục cần xác nhận nằm ở cuối tài liệu.

**Tài liệu thi công:** [Trans-Implementation-Plan.md](Trans-Implementation-Plan.md).

## 1. Mục tiêu và quyết định kiến trúc

Trans tạo phiên bản tiếng Anh cho website tiếng Việt đang hoạt động. Bản dịch được tạo theo yêu cầu hoặc theo lô, lưu bền vững và sử dụng lại khi khách truy cập. Biên tập viên duyệt và sửa bằng WordPress. Pilot chạy trên một bản sao website trước khi triển khai theo nhóm cấu hình cho khoảng 300 website.

| Quyết định | Thiết kế |
|---|---|
| Kiểu triển khai | Plugin thường, mã nguồn ở `multi-lang/Trans/`. Cùng mã chạy trong WordPress và WP-CLI. |
| Nội dung | Một bài/trang/UX Block tiếng Anh có ID riêng, lưu bằng API WordPress. Term tiếng Anh cũng có ID riêng. |
| Ngôn ngữ | Polylang quản lý ngôn ngữ, quan hệ bản dịch, switcher và URL. Pilot dùng một cặp Việt → Anh, thiết kế dữ liệu có mã ngôn ngữ đích. |
| URL | Giữ permalink tiếng Việt đang chạy. Dự kiến tiếng Anh dưới `/en/`. Xác nhận với cấu hình permalink, trang chủ và slug thực tế trên staging. |
| Dịch | Worker gọi API tương thích OpenAI Chat Completions theo lô segment. Frontend đọc nội dung đã lưu. |
| Xuất bản | Tạo nháp và duyệt thủ công. Dịch lại bài đã xuất bản tạo bản đề xuất cập nhật, áp dụng sau khi kiểm tra thay đổi đồng thời. |
| Chạy hàng loạt | Dùng hàng đợi bền vững và WP-CLI, ghi nội dung qua API WordPress. Dùng SQL để kiểm kê hoặc phục vụ các bảng nghiệp vụ của Trans. |

TranslatePress trong workspace là nguồn tham khảo cho bộ nhớ dịch theo chuỗi, công tắc ngôn ngữ và xử lý URL. Kiến trúc bản dịch thành bài riêng phù hợp với thao tác duyệt trong Classic Editor/UX Builder và quản lý Rank Math theo từng URL. Một site dùng một lớp quản lý ngôn ngữ khi chạy pilot. Nếu site đã có bản tiếng Anh công khai từ TranslatePress, GTranslate hoặc plugin khác, kiểm kê URL và dữ liệu trước khi chuyển đổi.

## 2. Phạm vi pilot

| Hạng mục | Tiêu chí bàn giao |
|---|---|
| Bài viết và trang | Tiêu đề, slug, nội dung HTML, trích đoạn, trang cha/con và ảnh đại diện. Có nút tạo bản Anh từng bài, thao tác theo lô và mở bản đã tạo từ trang quản trị. |
| Classic Editor | Giữ markup, shortcode, ảnh, embed và thuộc tính kỹ thuật. Dịch các node văn bản và thuộc tính dành cho người đọc đã biết. Kiểm tra lưu lại bằng editor. |
| Flatsome/UX Builder | Hỗ trợ shortcode xuất hiện trong mẫu pilot theo danh sách thuộc tính rõ ràng. Xử lý shortcode lồng, UX Block dùng chung, nút CTA và banner. Xác nhận mở, sửa, lưu bằng builder và giữ layout desktop/mobile. |
| Taxonomy | Dịch tên, slug, mô tả category/tag, giữ cây danh mục và ánh xạ quan hệ bài–term. Tạo một term đích cho mỗi term nguồn. |
| Giao diện | Trang chủ, menu chính, switcher, header/footer và chuỗi nhìn thấy trên các trang pilot. Thiết lập menu và các nhãn tĩnh theo ngôn ngữ. Kiểm kê form, widget và shortcode tùy chỉnh trước khi cam kết hỗ trợ. |
| SEO | Rank Math cho bài/trang/term thuộc phạm vi, Open Graph/Twitter, schema phổ biến trên mẫu pilot, canonical, hreflang, sitemap và robots. |
| Vận hành | Cấu hình API, thử kết nối, xem trước lô, tạm dừng, chạy lại phần lỗi, log và báo cáo token. |

Các adapter tùy site dành cho ACF, WooCommerce, editor/builder khác, schema tùy chỉnh và shortcode plugin riêng. Dịch ảnh chứa chữ, bình luận hàng loạt, bản dịch widget bên thứ ba tùy ý, giao diện quản trị WordPress và hệ điều phối tập trung cho 300 site nằm ngoài pilot. Với trường chưa hỗ trợ, ghi tên trường hoặc shortcode vào báo cáo. Nếu trường ảnh hưởng nội dung chính, giữ bản dịch ở trạng thái cần duyệt.

## 3. Lưu trữ và quan hệ dữ liệu

| Dữ liệu | Nơi lưu và quy tắc |
|---|---|
| Nội dung chính thức | WordPress posts, terms, post/term meta. Dùng media ID hiện có. Caption/alt theo ngữ cảnh bản Anh nằm trong nội dung tiếng Anh hoặc lớp render theo ngôn ngữ. Giữ metadata dùng chung của attachment. |
| Liên kết Việt–Anh | Quan hệ Polylang là nguồn chính thức cho frontend. Trans có bản ghi điều phối duy nhất theo loại đối tượng, ID nguồn và ngôn ngữ đích để chống tạo trùng và lưu tiến độ. Đọc quan hệ đã có trước khi tạo mới. Nếu hai nguồn dữ liệu mâu thuẫn, dừng mục đó để xử lý. |
| Lần chạy và hàng đợi | Bảng theo prefix website chứa job ID, đối tượng, fingerprint, trạng thái, lần thử, lịch thử lại, lease, thời điểm và mã lỗi. Có index cho trạng thái/lịch chạy. |
| Kết quả đã dịch | Lưu theo segment đã kiểm tra để tiếp tục lô dang dở. Khóa tái sử dụng gồm cặp ngôn ngữ, segment chính xác, ngữ cảnh, phiên bản glossary/chính sách và cấu hình model khi cần. |
| Bản đề xuất cập nhật | Lưu bộ trường đã dịch, fingerprint nguồn và fingerprint đích tại thời điểm tạo đề xuất. Hiển thị diff và kiểm tra lại trước khi áp dụng. |
| Cấu hình và bí mật | Lưu URL/model/ngôn ngữ trong options. Ưu tiên API key từ biến môi trường hoặc cấu hình server. Nếu nhập qua admin, giới hạn quyền, che key khi hiển thị và tránh autoload. |
| Thống kê | Lưu provider/model, số token khi API báo, thời gian và mã kết quả. Log kỹ thuật mặc định 30 ngày, có chính sách dọn riêng cho kết quả trung gian. Nội dung tiếng Anh đã xuất bản có vòng đời như bài WordPress. |

Fingerprint nguồn lấy từ các trường thực sự tham gia dịch, term và tham chiếu liên quan. Fingerprint đích dùng để bảo vệ chỉnh sửa biên tập. Thay đổi glossary/model chỉ áp dụng cho lần xử lý mới theo yêu cầu quản trị. Việc deactivate giữ dữ liệu. Xóa dữ liệu nội dung là thao tác độc lập có danh sách ID và bản sao lưu.

## 4. Luồng dịch và bảo toàn nội dung

1. Kiểm tra quyền, ngôn ngữ, loại đối tượng, bản đích đã có và cấu hình API. Khi import, gán Việt cho nội dung gốc chưa có ngôn ngữ theo lô đã kiểm kê.
2. Chụp fingerprint nguồn và đích. Tách từng trường thành các segment có ID, vị trí và ngữ cảnh. Tách từ cấu trúc gốc, giữ nguyên URL, ID, định dạng, mã nhúng, biến template và placeholder.
3. Với Flatsome, parser nhận diện shortcode lồng và sửa phần nội dung cùng các thuộc tính hiển thị được khai báo. Giữ nguyên CSS, class, thông số layout và cấu hình mobile. Mỗi UX Block cần dịch được tạo một lần. Lập quan hệ phụ thuộc, phát hiện vòng tham chiếu, remap ID/slug sau khi có đích. Kiểm tra cả block gọi từ theme/child theme.
4. Tra bộ nhớ dịch. Gom segment còn thiếu theo giới hạn token, gửi glossary và yêu cầu JSON theo ID. Dịch tiếng Anh tự nhiên, giữ tên riêng, số liệu, đơn vị, thông tin ưu đãi và các điều kiện gốc.
5. Kiểm tra JSON, số lượng ID, ID trùng hoặc thiếu, placeholder và cấu trúc. Bỏ kết quả sai, retry batch nhỏ hơn trong giới hạn. Ghép văn bản đã escape theo ngữ cảnh HTML, shortcode hoặc plain text. Báo lỗi khi cấu trúc không thể phục hồi.
6. Lưu bản nháp hoặc đề xuất cập nhật. Link nội bộ được ánh xạ theo ID và giữ query/fragment thích hợp. Khi đích tiếng Anh chưa công khai, giữ URL nguồn và ghi nhận để cập nhật sau. Kiểm tra lại khi cả hai bên xuất bản.
7. Lưu fingerprint hoàn tất, thông báo bản gốc đã đổi khi phát hiện thay đổi. Tái dịch phần liên quan khi biên tập viên yêu cầu.

### Từ khóa lặp, đơn vị dịch và số request

- Segment là một tiêu đề, đề mục, câu hoặc đoạn đủ ngữ cảnh. Gom các node chữ bị ngắt bởi thẻ inline bằng placeholder để AI đọc được cả câu. Tiêu đề bài, H2/H3, excerpt và thân bài có ID và vai trò riêng, có thể gửi chung một request. Mỗi request chứa nhiều segment theo giới hạn token.
- Một mục glossary khai báo cụm nguồn và cách dịch chuẩn hoặc quy tắc giữ nguyên, ví dụ cho thương hiệu, từ khóa chính và CTA. Cùng một nghĩa trong tiêu đề, đề mục và thân bài dùng cùng thuật ngữ. Cho phép biến thể ngữ pháp phù hợp. Khi cụm đa nghĩa hoặc kết quả lệch glossary, ghi cảnh báo để người duyệt xem. Giữ biến mẫu trong tiêu đề SEO khi triển khai adapter Rank Math.
- Từ khóa lặp trong các câu khác nhau vẫn đi cùng ngữ cảnh của từng câu. Chỉ tái sử dụng bản dịch khi cả segment và ngữ cảnh phù hợp. Dùng chung một kết quả khi trùng cache key trong cùng lô; chỉ lưu kết quả đã qua kiểm tra. Segment đã đổi hoặc có glossary/prompt khác cần khóa mới.
- Đếm số segment, cache hit và số request HTTP thực tế riêng. Tiền tố `EN:` của FakeProvider chỉ là dấu kiểm thử trên từng node chữ. Fixture giả lập phát sinh 0 request HTTP.

Trong Settings → Trans, lưu Base URL và API key rồi bấm **Tải danh sách model** để gọi `GET {base_url}/models`. Chọn gợi ý từ `data[].id` hoặc nhập model thủ công, lưu và kiểm tra riêng bằng Chat Completions. Danh sách dựa trên cấu hình đã lưu và không yêu cầu chọn model trước.

### Trạng thái và chống trùng

Hàng đợi có trạng thái chờ, đang chạy, chờ thử lại, thất bại, hủy và hoàn tất. Bản dịch có trạng thái nghiệp vụ riêng như nháp sẵn sàng duyệt, đã xuất bản và có đề xuất cập nhật.

Khóa duy nhất và claim có thời hạn bảo vệ khi bấm nhiều lần hoặc khi WordPress worker và CLI chạy đồng thời. Worker phải xác thực quyền claim trước khi ghi. Trước khi tạo bài, giữ chỗ theo khóa nghiệp vụ và dùng dấu nhận diện phiên dịch trên đối tượng do Trans quản lý. Sau sự cố giữa tạo bài, liên kết và hoàn tất, lượt chạy sau phải đối chiếu relation, dấu nhận diện và bản ghi điều phối để dùng lại bản nháp hoặc báo xung đột. Có màn hình đối chiếu bản nháp dở dang. Test riêng trường hợp worker bị tắt giữa các bước.

## 5. API, an toàn và giới hạn chi phí

- Agnes AI là cấu hình pilot. Trans có một cấu hình provider đang hoạt động gồm Base URL, model và credential; quản trị viên có thể đổi sang OpenAI hoặc gateway khác dùng Chat Completions tương thích. Kiểm tra kết nối lại sau khi đổi cấu hình. Khi đổi host, yêu cầu xác nhận và cấp credential cho host mới trước khi gửi. Provider có API khác cần adapter riêng. Nhiều profile, tự chuyển provider và fallback tự động là các lựa chọn mở rộng sau pilot.
- Hỗ trợ Base URL, API key, model, giới hạn thời gian, giới hạn batch và nút thử kết nối bằng mẫu ngắn. Chuẩn hóa Base URL với endpoint Chat Completions. Xác minh hành vi JSON và số token trên provider đã chọn.
- Thiết lập host do quản trị viên được cấp quyền xác nhận. Dùng HTTPS, kiểm tra host và địa chỉ đích, chặn truy cập loopback/link-local/private mặc định và chặn chuyển hướng tự động. Gateway nội bộ cần cấu hình riêng bằng allowlist phía máy chủ. Những nút enqueue, đổi cấu hình và duyệt bản dịch có quyền WordPress và nonce tương ứng.
- Payload gửi đi gồm các đoạn nội dung đủ để dịch và glossary cần thiết. Loại thông tin cấu hình, thông tin đăng nhập và dữ liệu ngoài phạm vi. Coi văn bản nguồn và đầu ra AI là dữ liệu, kiểm tra đầu ra trước khi ghi nội dung WordPress.
- Giới hạn song song theo site và provider, backoff cho 429/5xx, tuân thủ Retry-After nếu phù hợp. Lỗi credentials hoặc model sai dừng lô. Timeout có thể đã được provider tính phí, nên giới hạn số lần thử và ghi trạng thái chi phí chưa rõ.
- Có xem trước số mục và token ước tính, xác nhận lô theo ngân sách, dừng chờ khi chạm ngưỡng và báo mục lỗi theo nguyên nhân. Chi phí tính từ token đầu vào/đầu ra theo giá hợp đồng của provider hoặc dùng số liệu hóa đơn khi API không trả usage.

## 6. Rank Math và tiêu chí SEO

- Adapter dùng danh sách meta được xác minh trên bản Rank Math đang chạy. Dịch SEO title, description, focus keyword, title/description mạng xã hội cho bài/trang và term khi tương ứng. Giữ nguyên placeholder Rank Math và ảnh social khi dùng chung. Với trường kế thừa template, kiểm tra kết quả render tiếng Anh, nhất là trang chủ.
- Canonical mặc định là URL công khai của đúng bản ngôn ngữ. Custom canonical nguồn cần xem xét theo từng trang. Robots kế thừa theo chính sách nội dung đã duyệt. Rà URL, tên và mô tả trong schema, Open Graph và dữ liệu breadcrumb.
- Hreflang có cặp Việt–Anh hai chiều giữa URL công khai. Kiểm tra danh mục, trang chủ và bài chi tiết; giữ bản nháp khỏi switcher công khai, sitemap và liên kết hreflang. Kiểm tra sitemap và HTML thực tế sau khi xóa cache.
- Trước lúc xuất bản, so sánh mẫu URL Việt, status, canonical và HTML quan trọng với baseline. Kiểm tra slug trùng, redirect URL cũ nếu đổi slug, menu tiếng Anh, cache theo URL và link nội bộ sau khi crawler đi mỗi bản.
- Nếu cần gỡ bản tiếng Anh đã công khai, xác định trước URL nào tạm rút và URL nào chuyển hướng có chủ đích. Xóa cache, cập nhật sitemap và hreflang cùng đợt.

## 7. Kế hoạch pilot và triển khai 300 site

| Giai đoạn | Kết quả cần đạt |
|---|---|
| Kiểm kê staging | Ghi phiên bản WordPress, Polylang, Rank Math, Flatsome/child theme và plugin đang chạy. Chốt 30–50 mẫu gồm bài dài, trang chủ, trang builder, UX Block dùng chung, taxonomy, Rank Math ghi đè và shortcode lạ. |
| Hạ tầng | Cài plugin trên bản sao, xác minh mount cho WordPress/WP-CLI, cấu hình ngôn ngữ và API, chạy thử một bài từ nút admin và một bài từ CLI. |
| Pilot theo lô | Chạy lô xem trước, tạo nháp và kiểm tra cấu trúc, chất lượng tiếng Anh, SEO, token, lượt retry, tỷ lệ chỉnh tay và thời gian mỗi nhóm. |
| Xuất bản giới hạn | Duyệt nhóm trang mẫu, kiểm chứng URL và sitemap, chạy lại các lô để kiểm tra dùng lại bản dịch và không sinh bài trùng. |
| Mở rộng | Nhóm website theo theme/child theme, builder, SEO, plugin ngôn ngữ cũ và cấu hình máy chủ. Chạy thử trên site đại diện từng nhóm, sau đó triển khai theo đợt, đặt hạn mức dùng chung ở cấp provider. |

CLI cần hỗ trợ xem trước, enqueue theo bộ lọc, chạy worker, xem trạng thái và thử lại lỗi. Các job chạy theo từng site và có báo cáo để điều phối tập trung khi triển khai rộng. Lịch server gọi worker phù hợp hơn việc phụ thuộc vào lượt truy cập khi chạy số lượng lớn. Phương án khôi phục gồm snapshot DB trước pilot, danh sách bản ghi Trans đã tạo, khả năng tạm dừng worker và thu hồi bản xuất bản theo ID.

**Ước lượng pilot:** 8–12 ngày công cho Classic Editor, Rank Math và Flatsome phổ biến; 12–15 ngày nếu có nhiều shortcode riêng hoặc phụ thuộc theme/UX Block phức tạp. Số liệu này dùng để lập kế hoạch. Công duyệt toàn bộ kho bài, thời gian chạy hết lô và chi phí AI được tính sau benchmark.

## 8. Điều kiện nghiệm thu và các điểm còn mở

**Nghiệm thu:** tạo được bản Anh từ bài cũ, sửa được trong editor tương ứng, trang Việt giữ URL và nội dung; lần chạy lại dùng bản đã lưu; job gián đoạn tiếp tục được; bản chỉnh tay được bảo toàn; SEO và render desktop/mobile đạt trên bộ mẫu; có báo cáo các phần chưa hỗ trợ và chi phí mẫu.

| Điểm cần xác nhận | Mặc định đề xuất hoặc hành động trước khi go-live |
|---|---|
| Provider và model | Chọn qua mẫu dịch thật, kiểm tra JSON, chất lượng, chi phí và khả năng chịu lô. |
| Locale và cách viết | `en_US` và đường dẫn `/en/`; chốt glossary thương hiệu, CTA và tên riêng sau khi đọc mẫu. |
| Polylang và các tích hợp SEO | Kiểm thử phiên bản định dùng với Rank Math, Flatsome, custom post type UX Block và các mẫu permalink. Xác minh yêu cầu giấy phép nếu một tính năng cần bản trả phí. |
| Plugin dịch đang hoạt động | Kiểm kê thiết lập và các URL tiếng Anh hiện có. Chốt phương án chuyển URL theo từng site trước khi đổi lớp định tuyến. |
| Mức tự động hóa | Mặc định duyệt thủ công, tắt tự động dịch khi publish trong pilot. Chốt quota sau benchmark. |
| Phạm vi theme và dữ liệu tùy chỉnh | Lập danh sách mẫu shortcode, header/footer, field và schema từ site thật. Chốt adapter nào thuộc pilot sau kiểm kê. |

### Căn cứ từ workspace

Cấu hình `multi-lang/docker-compose.yml` đã khai báo mount `./Trans` cho WordPress và WP-CLI. Site từng trả HTTP 200 cho trang chủ và trang đăng nhập, có tài nguyên Flatsome trên frontend. Kiểm tra trực tiếp trạng thái container và plugin active còn phụ thuộc quyền truy cập Colima. Mã Rank Math trong `site/wp-content/plugins/seo-by-rank-math/` có các trường SEO/social nêu trên. Mã Flatsome chứa post type UX Block và logic xử lý shortcode. Các lớp của TranslatePress trong `translatepress-multilingual/includes/` dùng để đối chiếu bộ nhớ dịch, render và URL.
