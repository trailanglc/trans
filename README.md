# Trans — WordPress Vietnamese to English

Plugin hỗ trợ xây dựng phiên bản tiếng Anh cho website WordPress đã có nội dung tiếng Việt, kết hợp Polylang và AI tương thích Chat Completions. Trans giúp đội SEO chuẩn bị, kiểm tra và quản lý bản dịch mà không phải tạo từng bản tiếng Anh từ đầu.

## Tính năng

- Dịch bài viết, trang, UX Blocks, tên và mô tả danh mục/thẻ; quản lý cặp ngôn ngữ qua Polylang.
- Dịch trực tiếp hoặc xử lý hàng đợi nền; xem lịch sử và nhật ký lỗi.
- Tạo và cập nhật bản Anh, có thể kiểm tra bản nháp trước khi xuất bản.
- Cấu hình menu, footer, nhãn CTA, mục lục và một số chuỗi giao diện thường gặp.
- Chuyển ngôn ngữ VI/EN cho khách qua footer, menu header, nút nổi hoặc shortcode `[trans_language_switcher]`.
- Rà soát và đồng bộ link nội bộ tới bản Anh đã xác nhận; không tự đoán URL.
- Dùng ngữ cảnh Rank Math, glossary, bộ nhớ dịch và tùy chọn chất lượng; hỗ trợ giới hạn tốc độ API và retry khi gặp HTTP 429.

## Yêu cầu

| Thành phần | Yêu cầu |
| --- | --- |
| WordPress | 6.8 trở lên |
| PHP | 8.3 trở lên |
| Polylang | Cài và thiết lập tiếng Việt, English |
| AI | API tương thích Chat Completions, model hỗ trợ dịch và JSON |
| Theme/plugin | Tích hợp Flatsome (gốc hoặc child theme), UX Builder, Rank Math và Classic Editor nếu sử dụng |

Các plugin và theme bên thứ ba không được phân phối trong Trans.

## Cài đặt nhanh

1. Sao lưu website; thử trên staging trước.
2. Cài và cấu hình Polylang, đặt tiếng Việt mặc định, thêm English, gán đúng ngôn ngữ nội dung nguồn.
3. Tải gói `Trans.zip` từ [Releases](https://github.com/trailanglc/trans/releases) khi có phiên bản phù hợp hoặc dùng gói do quản trị dự án cung cấp.
4. WordPress → Plugins → Add New → Upload Plugin → cài đặt và kích hoạt.
5. Cài đặt → Trans → nhập Base URL, API key, model → lưu → kiểm tra kết nối.

## Tài liệu

- **[Hướng dẫn dành cho đội SEO (Wiki)](https://github.com/trailanglc/trans/wiki/T%C3%A0i-Li%E1%BB%87u-H%C6%B0%E1%BB%9Bng-D%E1%BA%ABn-C%C3%A0i-%C4%90%E1%BA%B7t-V%C3%A0-S%E1%BB%AD-D%E1%BB%A5ng):** quy trình đầy đủ có ảnh minh họa, từ cài Polylang đến kiểm tra website tiếng Anh.
- [Bản Markdown hướng dẫn SEO](Trans/docs/wiki/Home.md): mã nguồn tài liệu Wiki.
- [Hướng dẫn cập nhật qua GitHub Releases](Trans/docs/GITHUB-UPDATES.md): dành cho quản trị viên và kỹ thuật.
- [Đặc tả kỹ thuật](Trans/Trans-Specification.md).
- [Chính sách dữ liệu và quyền riêng tư](Trans/PRIVACY.md).

## Phiên bản và lưu ý

Mã nguồn hiện tại: `0.5.5`. Thông tin gói cài và trạng thái phát hành xem tại [Releases](https://github.com/trailanglc/trans/releases).

- Luôn kiểm tra bản dịch, liên kết và trạng thái SEO trước khi xuất bản. AI có thể dịch sai; Trans không bảo đảm thứ hạng SEO.
- Không chia sẻ API key; kiểm tra chi phí và chính sách dữ liệu của nhà cung cấp AI.
- Không xóa nội dung hoặc thay đổi permalink tiếng Việt chỉ để tạo bản tiếng Anh.
- Trước khi cập nhật plugin, sao lưu và tạm dừng worker/tác vụ nền, chờ job đang chạy hoàn tất.

## Giấy phép & tác giả

[GPL-2.0-or-later](Trans/LICENSE.txt) · **Thạch Thần Thánh** — [Telegram](https://t.me/xie_shi).

Trans là dự án độc lập, không phải plugin chính thức của WordPress, Polylang, Flatsome hoặc Rank Math.
