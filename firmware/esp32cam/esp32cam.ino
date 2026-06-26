/*
 * ESP32-CAM -> PHP server face recognition client.
 *
 * The board only CAPTURES a frame and POSTs the JPEG to the PHP backend's
 * /api/recognize endpoint. All detection / recognition happens server-side
 * (PHP + Python InsightFace), which is far more accurate than on-device.
 *
 * Board:  AI Thinker ESP32-CAM (select "AI Thinker ESP32-CAM" in Arduino IDE)
 * Libs:   esp32 core (>= 2.0.x) — no extra libraries required.
 *
 * Wiring/flashing: connect via FTDI, GPIO0 -> GND to enter flash mode.
 */

#include "esp_camera.h"
#include <WiFi.h>
#include <HTTPClient.h>

// ----------------------- USER CONFIG ----------------------------------------
const char* WIFI_SSID = "YOUR_WIFI_SSID";
const char* WIFI_PASS = "YOUR_WIFI_PASSWORD";

// PHP backend recognize endpoint. Use the server LAN IP, e.g.:
//   http://192.168.1.50:8080/api/recognize
const char* SERVER_URL = "http://192.168.1.50:8080/api/recognize";

const char* DEVICE_ID = "esp32cam-door-1";

// Seconds between captures. A motion sensor (PIR) is recommended for real use.
const unsigned long CAPTURE_INTERVAL_MS = 5000;
// ----------------------------------------------------------------------------

// AI Thinker ESP32-CAM pin map.
#define PWDN_GPIO_NUM     32
#define RESET_GPIO_NUM    -1
#define XCLK_GPIO_NUM      0
#define SIOD_GPIO_NUM     26
#define SIOC_GPIO_NUM     27
#define Y9_GPIO_NUM       35
#define Y8_GPIO_NUM       34
#define Y7_GPIO_NUM       39
#define Y6_GPIO_NUM       36
#define Y5_GPIO_NUM       21
#define Y4_GPIO_NUM       19
#define Y3_GPIO_NUM       18
#define Y2_GPIO_NUM        5
#define VSYNC_GPIO_NUM    25
#define HREF_GPIO_NUM     23
#define PCLK_GPIO_NUM     22

bool initCamera() {
  camera_config_t config;
  config.ledc_channel = LEDC_CHANNEL_0;
  config.ledc_timer   = LEDC_TIMER_0;
  config.pin_d0 = Y2_GPIO_NUM;
  config.pin_d1 = Y3_GPIO_NUM;
  config.pin_d2 = Y4_GPIO_NUM;
  config.pin_d3 = Y5_GPIO_NUM;
  config.pin_d4 = Y6_GPIO_NUM;
  config.pin_d5 = Y7_GPIO_NUM;
  config.pin_d6 = Y8_GPIO_NUM;
  config.pin_d7 = Y9_GPIO_NUM;
  config.pin_xclk  = XCLK_GPIO_NUM;
  config.pin_pclk  = PCLK_GPIO_NUM;
  config.pin_vsync = VSYNC_GPIO_NUM;
  config.pin_href  = HREF_GPIO_NUM;
  config.pin_sccb_sda = SIOD_GPIO_NUM;
  config.pin_sccb_scl = SIOC_GPIO_NUM;
  config.pin_pwdn  = PWDN_GPIO_NUM;
  config.pin_reset = RESET_GPIO_NUM;
  config.xclk_freq_hz = 20000000;
  config.pixel_format = PIXFORMAT_JPEG;

  // Use higher resolution when PSRAM is available for better accuracy.
  if (psramFound()) {
    config.frame_size   = FRAMESIZE_VGA;   // 640x480
    config.jpeg_quality = 10;              // lower = better quality
    config.fb_count     = 2;
  } else {
    config.frame_size   = FRAMESIZE_CIF;   // 400x296
    config.jpeg_quality = 12;
    config.fb_count     = 1;
  }

  esp_err_t err = esp_camera_init(&config);
  if (err != ESP_OK) {
    Serial.printf("Camera init failed: 0x%x\n", err);
    return false;
  }
  return true;
}

void connectWifi() {
  WiFi.mode(WIFI_STA);
  WiFi.begin(WIFI_SSID, WIFI_PASS);
  Serial.print("Connecting WiFi");
  while (WiFi.status() != WL_CONNECTED) {
    delay(500);
    Serial.print(".");
  }
  Serial.printf("\nConnected. IP: %s\n", WiFi.localIP().toString().c_str());
}

void sendFrame() {
  camera_fb_t* fb = esp_camera_fb_get();
  if (!fb) {
    Serial.println("Capture failed");
    return;
  }

  HTTPClient http;
  String url = String(SERVER_URL) + "?device_id=" + DEVICE_ID;
  http.begin(url);
  http.addHeader("Content-Type", "image/jpeg");
  // POST the raw JPEG bytes; the PHP backend reads php://input.
  int code = http.POST(fb->buf, fb->len);

  if (code > 0) {
    Serial.printf("HTTP %d: %s\n", code, http.getString().c_str());
  } else {
    Serial.printf("POST failed: %s\n", http.errorToString(code).c_str());
  }
  http.end();
  esp_camera_fb_return(fb);
}

void setup() {
  Serial.begin(115200);
  Serial.setDebugOutput(false);
  if (!initCamera()) {
    Serial.println("Halting: camera not available");
    while (true) delay(1000);
  }
  connectWifi();
}

void loop() {
  if (WiFi.status() != WL_CONNECTED) {
    connectWifi();
  }
  sendFrame();
  delay(CAPTURE_INTERVAL_MS);
}
