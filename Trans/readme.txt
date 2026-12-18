=== Trans ===
Tags: translation, polylang, multilingual, flatsome
Requires at least: 6.8
Requires PHP: 8.3
Stable tag: 0.5.5
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/old-licenses/gpl-2.0.html

Dịch nội dung tiếng Việt sang tiếng Anh trên WordPress với Polylang và API AI tương thích Chat Completions.

== Description ==

Trans hỗ trợ bài viết, trang, UX Block, danh mục/thẻ, hàng đợi nền hoặc dịch trực tiếp, đề xuất cập nhật, menu, footer, nhãn giao diện và rà soát link nội bộ. Bản dịch bài/trang mới được tạo dưới dạng nháp để quản trị viên kiểm tra. Danh mục/thẻ có hiệu lực ngay sau khi lưu.

Tác giả: Thạch Thần Thánh (https://t.me/xie_shi).
Trans là plugin độc lập; không phải sản phẩm chính thức của WordPress, Polylang, Flatsome, Rank Math hoặc nhà cung cấp AI. Các sản phẩm liên quan có giấy phép và điều khoản riêng, không được phân phối kèm trong gói này.

== Installation ==

1. Sao lưu database và mã nguồn; dùng staging trước khi triển khai thật.
2. Cài và kích hoạt Polylang, thiết lập vi (mặc định) và en, gán nội dung gốc đúng ngôn ngữ. Với Flatsome, bật dịch UX Blocks nếu sử dụng.
3. Tải ZIP Trans trong Plugins > Add New > Upload Plugin, cài và kích hoạt. Nếu nâng cấp, dùng chức năng thay thế phiên bản hiện tại sau khi dừng tác vụ nền.
4. Cài đặt > Trans: lưu Base URL, API key và model; kiểm tra kết nối.
5. Dịch danh mục/thẻ trước, sau đó trang/bài/UX Block. Kiểm tra bản dịch, liên kết Polylang và SEO trước khi xuất bản.
6. Cấu hình Menu & Footer, nhãn giao diện và Link nội bộ. Thử cả desktop và mobile với tài khoản khách.
7. Sau khi cài bản có updater, chọn kênh trong Cài đặt > Trans, kiểm tra bản mới và cập nhật thủ công trong Plugins khi đã dừng tác vụ nền. Bấm Tài liệu trong Trans để mở Wiki chính thức.

== Requirements ==

* WordPress 6.8+, PHP 8.3+; các extension PHP cần thiết gồm mbstring, DOM/libxml và OpenSSL (lưu key từ Admin), cùng kết nối database WordPress.
* Polylang có đủ ngôn ngữ vi/en; Flatsome (theme gốc hoặc child theme), Classic Editor, Rank Math và các plugin giao diện là tích hợp tùy site, không đi kèm ZIP.
* Nhà cung cấp AI có Chat Completions, trả JSON segment đúng yêu cầu. Cấu hình thông thường dùng HTTPS công khai; trường hợp mạng riêng yêu cầu cấu hình máy chủ được hỗ trợ rõ ràng.
* Hàng đợi cần WP-Cron hoạt động hoặc runner WP-CLI phù hợp; xem hướng dẫn chạy nền trên trang hàng đợi. Không dựa duy nhất vào việc mở Admin.

== External services and privacy ==

Xem PRIVACY.md về dữ liệu gửi tới AI, chi phí, lưu trữ và vận hành. Không đưa key hoặc nội dung nhạy cảm vào nhật ký hỗ trợ.

== Important notes ==

* AI có thể dịch sai, thiếu ngữ cảnh hoặc trả kết quả không hợp lệ; không bảo đảm SEO, thứ hạng hay chất lượng dịch tuyệt đối.
* Cần quyền sử dụng và gửi nội dung tới dịch vụ AI. Nhà cung cấp có thể tính tiền theo request/token; High Quality, thử lại và dịch lại có thể tăng chi phí.
* Không đổi provider/model/glossary khi còn công việc đang chạy. Không bật cấu hình FakeProvider dành cho kiểm thử.
* Dịch lại, áp dụng đề xuất, đồng bộ link và cập nhật taxonomy có thể thay đổi dữ liệu bản Anh đang tồn tại; cần rà trước.
* Trước khi nâng cấp/tắt/gỡ: tạm dừng worker, dừng runner ngoài nếu có và chờ job đang chạy hoàn tất. Khi vô hiệu hóa, các lịch cron Trans được dọn theo hook; lịch bên ngoài do quản trị viên quản lý.
* Tắt hoặc xóa plugin không chủ động xóa bài/trang/UX Block đã dịch, taxonomy, liên kết Polylang, menu, bảng dữ liệu, cấu hình, cache hoặc API key. Xóa key đã lưu trong Cài đặt > Trans trước khi gỡ nếu không còn dùng; key từ cấu hình máy chủ phải được loại bỏ ở máy chủ. Không tự xóa bảng bằng SQL khi chưa sao lưu và xác minh dữ liệu.
* Khi chuyển site hoặc đổi WordPress salts, key mã hóa đã lưu có thể không đọc được; cần nhập lại nếu kiểm tra kết nối thất bại.

== Changelog ==

= 0.5.5 =
* Thêm bộ chuyển ngôn ngữ VI/EN cho khách: mặc định ở cuối trang, chọn menu header, nút nổi hoặc chỉ shortcode [trans_language_switcher]. Hỗ trợ dạng ngang, dropdown, mã VI/EN và quốc kỳ.
* Dùng URL bản dịch từ Polylang, không liên kết bản nháp hoặc nội dung chưa công khai; giữ link chuyển ngôn ngữ khi đồng bộ link nội bộ và khi dịch UX Block. Không gọi API AI cho bộ chuyển ngôn ngữ.
* Cải thiện dịch nhãn CTA và mục lục bằng prompt theo vai trò, thuật ngữ giao diện chuẩn và glossary; đề xuất tùy chỉnh không dùng cache cũ. Bảo vệ số, ký hiệu, placeholder và hiển thị số request/cache hit.
* Chuyển liên kết Tài liệu sang cột mô tả ở danh sách plugin đã cài; bổ sung hướng dẫn cấu hình bộ chuyển ngôn ngữ.
* Giữ nguyên luồng dịch bài viết và worker; thêm kiểm thử hồi quy cho nhãn, shortcode và link chuyển ngôn ngữ.

= 0.5.4 =
* Phát hành chính thức từ RC.2: kiểm tra cập nhật GitHub Releases, nhận diện link nội bộ HTTP/HTTPS cùng hostname và giữ nguyên các kiểm tra phạm vi.
* Thêm liên kết hướng dẫn sử dụng Wiki ở danh sách plugin và các trang quản trị Trans.

= 0.5.4-rc.2 =
* Nhận diện nội bộ HTTP/HTTPS cùng hostname ở cổng web mặc định; giữ HTTPS, phạm vi thư mục và kiểm tra HTTP/canonical nghiêm ngặt.

= 0.5.4-rc.1 =
* Tích hợp kiểm tra GitHub Releases với kênh Production/Staging, SHA-256 và cập nhật thủ công sau khi dừng worker.

= 0.5.3 =
* Giới hạn API dùng chung từng website (30 RPM, khoảng cách 1.5 giây mặc định), cooldown HTTP 429, cấu hình và bộ đếm trong Settings.

= 0.5.2 =
* Hàng đợi và dịch trực tiếp, hỗ trợ taxonomy, khôi phục công việc và nhật ký lỗi.
* Đồng bộ link, menu/footer và nhãn tiếng Anh trên Flatsome.
* Ngữ cảnh Rank Math, glossary, chế độ Standard và High Quality, kiểm tra cấu trúc bản dịch.
* Bổ sung giấy phép, thông báo dữ liệu AI và hướng dẫn triển khai.

== License ==

GPL-2.0-or-later. See LICENSE.txt for the full GPL version 2 text.
Distributed without warranty as set out in the license.
