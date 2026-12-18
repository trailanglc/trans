# Trans — Dữ liệu, AI và lưu ý vận hành

Tài liệu mô tả hành vi của plugin, không phải chính sách riêng tư hoàn chỉnh của website hoặc cam kết của nhà cung cấp AI. Quản trị viên cần điều chỉnh chính sách của site theo dịch vụ thực tế và dữ liệu được xử lý.

## Dữ liệu gửi đi

| Thao tác | Dữ liệu/đích |
|---|---|
| Dịch, dịch lại, tạo đề xuất | Các segment cần dịch: tiêu đề, excerpt, nội dung, caption/alt, mô tả taxonomy, nhãn menu/giao diện tùy thao tác; glossary và ngữ cảnh tài liệu. Nếu bật Rank Math, có thể thêm tiêu đề SEO, mô tả SEO và từ khóa nguồn. Gửi đến API AI do quản trị viên cấu hình. |
| Kiểm tra kết nối | Nội dung thử nghiệm và thông tin xác thực tới API đã cấu hình. |
| Tải model | Yêu cầu danh sách model tới API đã cấu hình. |
| Kiểm tra cập nhật plugin | GitHub Releases công khai (api.github.com, github.com và máy chủ lưu asset của GitHub). GitHub nhận thông tin kết nối HTTP/IP thông thường; Trans không gửi API key AI, nội dung dịch hay dữ liệu job. |
| Đồng bộ/rà link | Xử lý dữ liệu link trong site; một số thao tác kiểm tra đích dùng HTTP. Không cần gọi AI để đồng bộ link. |

API key dùng để xác thực nhà cung cấp. Không đưa dữ liệu cá nhân, tài liệu bí mật hoặc nội dung không có quyền chia sẻ vào công việc dịch. Kiểm tra điều khoản, lưu trữ và vị trí xử lý dữ liệu của provider; Trans không kiểm soát chính sách phía provider.

## Dữ liệu trên WordPress

- Nội dung dịch, liên kết ngôn ngữ, menu, taxonomy, đề xuất, cache segment, job, ID người yêu cầu và cấu hình được lưu trong WordPress/database.
- API key từ Admin được mã hóa AES-256-GCM dựa trên WordPress salt và không autoload; có thể dùng key từ cấu hình máy chủ thay thế. Sao lưu và bảo vệ database, wp-config và key; mã hóa không thay thế việc bảo vệ máy chủ.
- Nhật ký lỗi và nhật ký link hỗ trợ chẩn đoán; có thể chứa ID, thông số request, mã lỗi và thông tin kỹ thuật. Cơ chế dọn log sau 30 ngày phụ thuộc cron hoạt động. Dữ liệu khác không tự hết hạn theo chính sách 30 ngày này.
- Không tự xóa bản dịch hoặc dữ liệu khi vô hiệu hóa/gỡ Trans. Muốn xóa key đã lưu, dùng nút **Xóa API key đã lưu**; key server phải được quản lý tại máy chủ. Nếu đã sao lưu, key cũ vẫn có thể tồn tại trong bản sao lưu; thu hồi key ở provider khi cần.

## An toàn vận hành

- Sao lưu và thử trên staging. Kiểm tra nội dung, URL, lỗi HTML/shortcode và SEO trước khi xuất bản.
- AI có thể không chính xác; quản trị viên chịu trách nhiệm rà soát nội dung. Plugin không cam kết thứ hạng SEO hay tính chính xác của bản dịch.
- API có thể tính phí khi dịch, thử lại, tải model hoặc kiểm tra kết nối tùy provider; High Quality có thêm lượt xử lý.
- Khi thay đổi cấu hình hoặc phiên bản, tạm dừng công việc nền, dừng runner ngoài và chờ các job đang chạy kết thúc. Không tự động xóa database trong quá trình gỡ plugin.
- Đầu mối hỗ trợ kỹ thuật: Thạch Thần Thánh — https://t.me/xie_shi. Không gửi thông tin đăng nhập, API key hoặc toàn bộ bản sao database vào yêu cầu hỗ trợ.
