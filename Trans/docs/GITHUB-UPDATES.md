# GitHub Releases — Trans

## Cài đặt lần đầu và cập nhật

- Cài ZIP phiên bản có updater (0.5.4-rc.1 hoặc mới hơn) bằng WordPress, giữ đúng thư mục `Trans/trans.php` (phân biệt hoa thường).
- Settings → Trans → Cập nhật Trans: Production mặc định chỉ nhận bản ổn định; Staging nhận cả RC và ổn định (chọn bản mới nhất). Bấm Lưu kênh và kiểm tra. Không tự hạ phiên bản khi đổi kênh.
- WordPress tự kiểm tra theo lịch của core; cache metadata của GitHub 12 giờ, lỗi backoff 15 phút. Settings bình thường chỉ đọc cache. Không gửi API key hoặc văn bản dịch tới GitHub.
- Trước khi cài, sao lưu files/database, tạm dừng worker, dừng WP-CLI/scheduler ngoài, chờ job đang chạy kết thúc; không thực hiện dịch trực tiếp hay đồng bộ link khi đang cài. Trong Plugins, bấm cập nhật. Sau khi kiểm tra schema, cấu hình, link và dịch thử, bật lại worker. Job đang chờ được giữ lại.
- Phiên bản đầu chỉ cho cài thủ công; không bật tự cài ngay cả khi WordPress có nút auto-update. Không hỗ trợ cập nhật từ GitHub cho multisite hoặc thư mục plugin đã đổi tên; sử dụng nâng cấp ZIP theo quy trình bảo trì.
- Gói GitHub được kiểm tra SHA-256 và kích thước dựa trên metadata asset do GitHub cung cấp trước khi giải nén. Đây là kiểm tra tính toàn vẹn dựa trên HTTPS/tài khoản GitHub, không phải chữ ký độc lập.
- Nếu bị lỗi, kiểm tra nguồn release và nhật ký WordPress, không thay đổi checksum để ép cài. Khôi phục ZIP cũ và bản sao database phù hợp nếu nâng cấp thất bại.

## Phát hành

1. Tăng Version header và TRANS_VERSION đồng nhất (readme Stable tag chỉ tăng khi stable). Ghi changelog. Chạy `bash scripts/check-release.sh` và `bash scripts/build-release.sh`.
2. Chạy nghiệm thu Docker (tests/production/run.sh all) và nâng cấp thực tế trên staging trước khi stable. Kiểm tra toàn bộ Git diff, chỉ commit mã nguồn hợp lệ. Không commit site, database, wp-config, token, ZIP hoặc file cá nhân.
3. Workflow mẫu `docs/github-release-workflow.yml` phải nằm ở `.github/workflows/trans-release.yml` tại **gốc Git** (một cấp trên thư mục Trans hiện tại). Thiết lập environment `trans-release` với người duyệt nếu gói GitHub hỗ trợ; bảo vệ tag v* và quyền tạo release. Workflow chưa được kích hoạt chỉ vì có file mẫu.
4. Tạo tag đúng version, ví dụ `v0.5.4-rc.1`. Workflow chỉ xuất bản theo tag được chủ động push. ZIP có thư mục Trans, asset tên cố định Trans.zip và Trans.zip.sha256. GitHub tự tạo digest của file được upload; updater chỉ nhận khi digest hợp lệ. Không thay asset của tag đã phát hành; tăng version nếu cần sửa.
5. RC có cờ prerelease và stable không có. Chỉ đẩy stable sau nghiệm thu bản staging. Với nhiều site, triển khai từng nhóm nhỏ.

CI mẫu kiểm thử offline, không thay thế nghiệm thu Docker và live-upgrade. Tài khoản GitHub/repository là nguồn tin cậy; bật MFA, giới hạn quyền phát hành và review code.
