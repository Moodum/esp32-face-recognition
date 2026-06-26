# ESP32-CAM Face Recognition (PHP + Python)

ระบบจดจำใบหน้าด้วย **ESP32-CAM** ที่ถ่ายรูปแล้วส่งไปวิเคราะห์ที่เซิร์ฟเวอร์
โดยใช้ **PHP + MySQL** เก็บข้อมูล/ค้นหาสมาชิก และ **Python (FastAPI + InsightFace)**
สำหรับแปลงใบหน้าเป็น embedding และเทียบความเหมือน

## สถาปัตยกรรม

```
                      POST JPEG (/api/recognize)
 [ESP32-CAM] ───────────────────────────────────▶ [backend-php : Apache+PHP]
   ถ่ายรูป                                            │  ├─ REST API
                                                      │  ├─ Web Admin UI
                                                      │  └─ ค้นหา/เทียบ embedding (cosine)
                                                      │
                                       embed(image)   ▼
                                   ┌──────────────────────────┐
                                   │ face-service (Python)     │
                                   │ FastAPI + InsightFace     │
                                   │ รูป → embedding 512 มิติ   │
                                   └──────────────────────────┘
                                                      │
                                                      ▼
                                              [ MySQL: members,
                                                face_embeddings,
                                                recognition_logs ]
```

**ทำไมไม่จดจำใบหน้าบน ESP32-CAM โดยตรง?** ESP32-CAM มี RAM/CPU จำกัด ระบบจดจำในตัว
ความแม่นยำต่ำและรองรับคนได้น้อย จึงให้บอร์ดทำแค่ "ถ่าย + ส่ง" ส่วนการวิเคราะห์ทำที่
เซิร์ฟเวอร์ที่แรงกว่ามาก ได้ความแม่นยำสูงกว่ามาก

## ความแม่นยำ

- โมเดล `buffalo_l` (ArcFace) ของ InsightFace: ระดับ state-of-the-art (~99.x% บน LFW)
- เก็บใบหน้าได้หลายรูปต่อคน (หลายมุม/หลายแสง) → ตรวจจับแม่นขึ้น
- ปรับ `MATCH_THRESHOLD` ได้: ค่าสูง = เข้มงวด (false match น้อยลง แต่ปฏิเสธคนจริงมากขึ้น)
- ปัจจัยจริงที่กระทบ: คุณภาพเลนส์ ESP32-CAM (OV2640), แสง, มุม, ระยะ → แนะนำกล้องตรงหน้า
  ระยะ ~0.5–1.5 ม. และมีแสงพอ

## โครงสร้างโปรเจค

```
firmware/esp32cam/esp32cam.ino   # โค้ด Arduino สำหรับ ESP32-CAM
face-service/                    # Python FastAPI + InsightFace
backend-php/                     # PHP REST API + MySQL schema + Admin UI
docker-compose.yml               # รันทั้งระบบ
.env.example                     # ตัวอย่างค่าตั้งค่า
```

## เริ่มใช้งาน (Docker)

```bash
cp .env.example .env
docker compose up -d --build
```

ครั้งแรก `face-service` จะดาวน์โหลดโมเดล InsightFace (ตอน build image) อาจใช้เวลาสักครู่

เปิดหน้าแอดมิน: <http://localhost:8080>

- **ลงทะเบียน** — กรอกข้อมูล + ถ่ายรูปจากกล้อง/อัปโหลดไฟล์
- **สมาชิก** — ดู/ลบสมาชิก
- **ค้นหา** — ค้นหาจากชื่อ/รหัส/อีเมล/เบอร์
- **ประวัติการตรวจจับ** — log จาก ESP32-CAM

## REST API

| Method | Path | คำอธิบาย |
|--------|------|----------|
| POST | `/api/enroll` | ลงทะเบียน (multipart: `image` + `name`,`code`,`email`,`phone`,`note`; ส่ง `member_id` เพื่อเพิ่มใบหน้าให้คนเดิม) |
| POST | `/api/recognize` | ระบุใบหน้า (multipart `image` หรือ raw JPEG body; `device_id`) |
| GET | `/api/members` | รายชื่อสมาชิก |
| GET | `/api/search?q=` | ค้นหาสมาชิก |
| GET | `/api/logs` | ประวัติการตรวจจับล่าสุด |
| DELETE | `/api/members/{id}` | ลบสมาชิก |
| GET | `/api/health` | health check |

ตัวอย่าง recognize:
```bash
curl -X POST "http://localhost:8080/api/recognize?device_id=test" \
  --data-binary @face.jpg -H "Content-Type: image/jpeg"
```

## ตั้งค่า ESP32-CAM

1. เปิด `firmware/esp32cam/esp32cam.ino` ใน Arduino IDE
2. แก้ `WIFI_SSID`, `WIFI_PASS`, และ `SERVER_URL` (ใช้ IP ของเครื่องที่รัน backend เช่น `http://192.168.1.50:8080/api/recognize`)
3. เลือกบอร์ด **AI Thinker ESP32-CAM**, ต่อ FTDI, `GPIO0 → GND` เพื่อเข้าโหมด flash
4. อัปโหลด แล้วถอด GPIO0 ออก กด reset — เปิด Serial Monitor (115200) ดูผล

## หมายเหตุด้านความเป็นส่วนตัว/ความปลอดภัย
- ข้อมูลใบหน้าเป็นข้อมูลส่วนบุคคล (PDPA/GDPR) ควรขอความยินยอมและจำกัดสิทธิ์เข้าถึง
- ควรรันหลัง reverse proxy + HTTPS และเพิ่มระบบยืนยันตัวตนสำหรับหน้าแอดมินก่อนใช้งานจริง
