# CodeSync — Hệ thống Soạn thảo Mã nguồn Cộng tác Phân tán (Sequence CRDT / LSEQ)

Đồ án môn học **Hệ tính toán phân bố (NT533.R12)** — Khoa Mạng máy tính và Truyền thông, Trường Đại học Công nghệ Thông tin (ĐHQG-HCM).  
**Đề tài 30:** *CRDT-based Collaborative Application (Advanced option: Collaborative Text / Code Editing)*.

* **Nhóm thực hiện:** Nhóm 02 — Lớp `NT533.R12.1`
  * Nguyễn Đức Duy (`24520386`)
  * Đinh Nguyễn Tường Duy (`24520366`)
  * Lê Huy Hiếu (`24520493`)
  * Trần Minh Toàn (`24521798`)
* **Giảng viên hướng dẫn:** ThS. Nguyễn Văn Bảo

---

## 1. Mục tiêu & Tính chất Hệ phân tán

Hệ thống xây dựng môi trường soạn thảo mã nguồn cộng tác thời gian thực theo mô hình **Operation-based Sequence CRDT (CmRDT)**, đạt được **Strong Eventual Consistency (SEC)** mà không cần máy chủ trung tâm phân xử xung đột hay khóa tài nguyên phân tán:

1. **Zero-Install Smart Client:** Toàn bộ lõi thuật toán CRDT (`public/assets/js/crdt_lseq.js`) chạy trực tiếp trên RAM trình duyệt của từng thiết bị khách. Người dùng chỉ cần mở trình duyệt qua đường dẫn phòng cộng tác mà không cần cài đặt thêm công cụ ngoài.
2. **Dumb WebSocket Relay (`realtime-relay/server.js`):** Máy chủ WebSocket đóng vai trò trạm trung chuyển thuần túy theo từng phòng (`room_code`), không giải quyết xung đột và không duy trì thuật toán sắp xếp văn bản.
3. **Chịu lỗi Mạng & Cộng tác Ngoại tuyến (Offline Resilience):** Cho phép các Client ngắt mạng thực tế hoặc giả lập độ trễ, tiếp tục chỉnh sửa cục bộ với độ trễ bằng `0 ms`, và tự động hội tụ hoàn toàn khi kết nối lại qua cơ chế `sync` theo offset + `epoch`.

---

## 2. Kiến trúc Hệ thống (Control Plane vs Data Plane)

Hệ thống tách bạch rõ rệt giữa **mặt phẳng điều khiển** và **mặt phẳng dữ liệu thời gian thực**:

```text
+-------------------------------------------------------------------+
|              TRÌNH DUYỆT CLIENT (Smart Client - Zero Install)     |
|  CodeMirror 5 (editor_app.js)  <-->  CRDTEngine (crdt_lseq.js)    |
|  - Xử lý cục bộ O(log N), độ trễ 0 ms                             |
|  - Hàng đợi pendingOutgoing khi mất mạng / Offline                |
+-------------------------------+-----------------------------------+
                                | WebSocket (/ws?token=<HS256_JWT>)
                                v
+-------------------------------------------------------------------+
|          DATA PLANE: Dumb WebSocket Relay (Node.js + ws)          |
|  - Xác thực Stateless JWT (HS256) không cần truy vấn DB           |
|  - Broadcast thao tác insert/delete cô lập theo room_code         |
|  - Lưu tạm trạng thái phòng ra đĩa (Atomic Write) & quản lý epoch |
+-------------------------------------------------------------------+
                                ^
                                | Cấp Stateless JWT (/ws-token)
+-------------------------------+-----------------------------------+
|          CONTROL PLANE: Web App & Storage (PHP 8 + MySQL)         |
|  - Quản lý phòng cộng tác, phân quyền (owner / editor / viewer)   |
|  - Lưu trữ phiên bản Snapshot & khôi phục trạng thái nền          |
+-------------------------------------------------------------------+
```

---

## 3. Thuật toán & Cơ chế Phân tán Cốt lõi

### 3.1. Thuật toán LSEQ-hash (`public/assets/js/crdt_lseq.js`)
* **Định danh bất biến (Total Order):** Mỗi ký tự là một `Atom` mang bộ ba khóa $\langle \text{pos}, \text{site\_id}, \text{clock} \rangle$ cùng cờ xóa logic `is_deleted` (Tombstone):
  1. So sánh vector vị trí `pos` theo thứ tự từ điển (*Lexicographical Order*).
  2. Phá vỡ thế hòa (*Tie-breaking*) khi hai máy gõ đồng thời vào cùng một tọa độ bằng `site_id` (sinh hậu tố duy nhất qua `crypto.randomUUID()`).
  3. Phân biệt các thao tác kế tiếp của cùng một máy và ngăn chặn **lỗi xóa nhầm ký tự mới (*False Deletion Anomaly*)** khi gói tin xóa đến trễ bằng `clock`.
* **Cây cơ số hàm mũ & Chống tràn 32-bit:** Dung lượng không gian tại độ sâu $d$ mở rộng theo $2^{\min(30,\; b + d)}$ (với $b = 4$, `step = 10`), loại bỏ lỗi tràn số nguyên 32-bit có dấu khi độ sâu tăng cao.
* **Chiến lược biên thích ứng `LSEQ-hash` (`_strategyForPrefix`):**
  * Tầng $d = 0$ sử dụng **`Boundary+`** (chọn lệch sát cận trái) để tối ưu thao tác gõ tuần tự từ trái sang phải.
  * Từ tầng $d \ge 1$ sử dụng hàm băm **FNV-1a 32-bit** trên `prefix` và `depth` để chọn tất định **`Boundary+`** hoặc **`Boundary-`**, chống bùng nổ chiều sâu vector trong kịch bản chèn ngược liên tục ở đầu tài liệu.
* **Độ phức tạp xử lý:** Duy trì mảng `atoms` luôn sắp xếp; thao tác chèn từ xa và đánh dấu xóa Tombstone đều thực hiện bằng **tìm kiếm nhị phân (`_bisectLeft`)** với độ phức tạp $O(\log N)$.

### 3.2. Giao thức Đồng bộ, `epoch` và Bền vững Dữ liệu (`realtime-relay/server.js`)
* **Xác thực Stateless & Phân quyền ghi:** Xác thực chữ ký `HS256` JWT trực tiếp trên kết nối WebSocket (`/ws?token=...`), tự làm mới token qua `GET /api/rooms/{code}/ws-token` khi hết hạn (mã đóng `4001`), và chặn mọi gói tin `insert`/`delete`/`reset_snapshot` từ quyền `viewer`.
* **Kiểm tra tính hợp lệ & Idempotency:** Mọi gói tin CRDT đều được kiểm tra schema (`isValidCrdtPacket`). Phía Client tự động loại bỏ các thao tác trùng lặp dựa trên bộ ba định danh (`sameAtomId`) và cờ Tombstone.
* **Cơ chế `epoch` chống phân kỳ sau `reset_snapshot`:** Mỗi phòng duy trì biến đếm `epoch`. Khi có thành viên khôi phục phòng về một Snapshot khác (`reset_snapshot`), Relay tăng `epoch + 1` và xóa `packetHistory` cũ; mọi Client đang Offline ở `epoch` cũ khi kết nối lại (`sync`) sẽ được Relay phát hiện lệch `epoch` và ép đồng bộ lại từ `offset = 0` của `epoch` mới.
* **Lưu đĩa nguyên tử & Thu hồi RAM:** Trạng thái phòng (`epoch`, `baseSnapshot`, `packetHistory`) được ghi định kỳ ra `storage/relay_state/*.json` theo cơ chế **Atomic Write** (ghi file `.tmp` rồi `fs.renameSync`) để khôi phục khi Relay khởi động lại, kết hợp thu hồi RAM các phòng nhàn rỗi quá hạn (`ROOM_IDLE_TTL_MS`).

---

## 4. Cấu trúc Thư mục Chính

```text
CodeSync_LSEQ-CRDT_NT533/
├── public/assets/js/
│   ├── crdt_lseq.js          # Lõi Sequence CRDT LSEQ-hash (Browser & Node.js UMD)
│   └── editor_app.js         # Client đồng bộ CodeMirror 5, con trỏ từ xa & hàng đợi Offline
├── realtime-relay/
│   ├── server.js             # Node.js Dumb WebSocket Relay Server (JWT, room, epoch, persistence)
│   ├── test_crdt.js          # Unit tests tính hội tụ, Tombstone, tràn bit & chèn ngược LSEQ-hash
│   └── test_relay.js         # Integration tests Relay (JWT, quyền ghi, persistence, epoch sync)
├── app/                      # Control Plane (PHP 8 MVC): phòng cộng tác, Snapshot, cấp phát JWT
├── database/                 # Schema MySQL & script nạp dữ liệu khởi tạo (setup_db.php)
├── deploy/                   # Dockerfile.php, Dockerfile.relay, nginx.conf.example, ecosystem.config.cjs
├── docker-compose.yml        # Triển khai đồng bộ 3 container (MySQL + Web + WebSocket Relay)
└── start_dev.ps1             # Script khởi chạy nhanh môi trường phát triển trên Windows
```

---

## 5. Hướng dẫn Cài đặt & Chạy Hệ thống (Reproducibility)

### Cách 1: Triển khai nhanh bằng Docker Compose (Khuyên dùng)
Yêu cầu: Docker & Docker Compose.
```bash
cp .env.example .env
docker compose up -d --build
```
* **Web App:** `http://localhost:8000`
* **WebSocket Relay:** `ws://localhost:8765/ws` (kiểm tra trạng thái tại `http://localhost:8765/health`)

### Cách 2: Chạy cục bộ trên Windows (PHP + MySQL + Node.js)
1. Khởi động dịch vụ **MySQL** (cổng `3306`) và nạp cơ sở dữ liệu khởi tạo:
   ```powershell
   php database/setup_db.php
   ```
2. Khởi động đồng thời Web Server và Node.js WebSocket Relay:
   ```powershell
   powershell -ExecutionPolicy Bypass -File start_dev.ps1
   ```
* **Tài khoản mẫu (mật khẩu chung `123456`):** `duynd@codesync.uit.edu.vn`, `duydnt@codesync.uit.edu.vn`, `sinhvien@codesync.uit.edu.vn`.

---

## 6. Kiểm thử Tự động & Kịch bản Demo Phân tán

### 6.1. Chạy bộ kiểm thử tự động (Node.js)
```powershell
cd realtime-relay
npm install
npm test
```
Lệnh `npm test` thực thi lần lượt 2 bộ kiểm thử:
* `node test_crdt.js`: Kiểm chứng hội tụ khi gõ đồng thời và nhận gói tin đảo lộn thứ tự, tính bất biến (Idempotency) với Tombstone, khởi tạo từ `loadBaseSnapshot`, không tràn số nguyên 32-bit ở độ sâu `depth > 30`, và giới hạn chiều sâu khi chèn ngược liên tục 150 ký tự tại `index = 0`.
* `node test_relay.js`: Kiểm chứng xác thực JWT (`4001`), chặn quyền `viewer`, từ chối gói tin CRDT sai schema, đồng bộ qua `sync_batch` sau khi khởi động lại Relay từ đĩa, và xử lý lệch `epoch` sau `reset_snapshot`.

### 6.2. Kịch bản kiểm chứng trực tiếp trên giao diện (CRDT LSEQ Inspector)
Trong giao diện phòng soạn thảo, mở thanh **CRDT LSEQ Inspector** để quan sát trực tiếp cấu trúc `Atom` trong RAM (`pos`, `site#clock`, `Live`/`Tombstone`) và luồng gói tin WebSocket theo 3 kịch bản:
1. **Gõ đồng thời có độ trễ:** Đặt *Trễ giả lập* = `1500 ms` trên hai trình duyệt khác nhau, gõ cùng lúc vào một vị trí $\rightarrow$ xác nhận văn bản hội tụ giống nhau hoàn toàn sau khi gói tin trao đổi xong.
2. **Mất mạng cục bộ & Kết nối lại:** Bấm **Giả lập Ngắt mạng** trên một máy (hoặc tắt Wi-Fi thật), tiếp tục sửa trên cả hai máy $\rightarrow$ kết nối lại để quan sát `pendingOutgoing` xả hàng đợi và hội tụ không mất dữ liệu.
3. **Khôi phục Snapshot giữa chừng:** Một máy đang ở chế độ Offline trong khi máy khác nhấn Khôi phục Snapshot $\rightarrow$ khi máy Offline nối lại, xác nhận tự động chuyển sang `epoch` mới và đồng bộ chính xác.

---

## 7. Phân tích Đánh đổi (Trade-offs) & Hướng Mở rộng

* **Chi phí lưu trữ Tombstone:** Để giữ vững tọa độ tham chiếu cho các gói tin đến trễ, các ký tự bị xóa vẫn được giữ lại dưới dạng Tombstone (`is_deleted = true`). Về lâu dài, có thể bổ sung cơ chế dọn rác phân tán (*Tombstone Garbage Collection*) hoặc nén vùng nguội (*Flattening* tương tự Treedoc) khi toàn bộ thành viên đã đồng bộ qua một mốc `epoch` mới.
* **Khả năng mở rộng Relay Server:** Phiên bản hiện tại chạy một tiến trình Relay Node duy nhất (có thể trở thành điểm nghẽn hoặc *Single Point of Failure*). Trong môi trường quy mô lớn, có thể nhân bản nhiều Relay Node sau Load Balancer và đồng bộ gói tin liên node thông qua **Redis Pub/Sub** hoặc chuyển sang mô hình **Peer-to-Peer (WebRTC DataChannel)** cho nhóm cộng tác nhỏ.
