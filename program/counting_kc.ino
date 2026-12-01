#include <dummy.h>

#include <WiFi.h>
#include <HTTPClient.h>

#define prox1 18

// --- PENGATURAN WI-FI ---
const char* ssid = "PC KC";
const char* password = "Pelabuhan1";

// --- URL LOCALHOST ---
const char* serverUrl = "http://192.168.137.1/counting_kc/index.php"; 

int count = 0;
unsigned long waktu_sekarang = 0;
unsigned long waktu_sebelumnya = 0;
unsigned long selisih_waktu = 0;

// Batas timeout 5 menit dalam milidetik (5 menit * 60 detik * 1000 ms)
const unsigned long BATAS_TIMEOUT = 300000; 

// Variabel untuk manajemen Heartbeat/Ping tanpa delay
unsigned long waktu_ping_terakhir = 0;
const unsigned long interval_ping = 5000; // Kirim ping setiap 5 detik

// VARIABEL BARU: Deteksi Transisi Non-Blocking (Menggantikan while loop)
bool status_pin_sebelumnya = HIGH; // Default HIGH karena INPUT_PULLUP
unsigned long waktu_bounce_terakhir = 0;
const unsigned long jeda_debounce = 200; // Filter bounce 200ms

// FUNGSI PEMBANTU: Kirim POST Request dengan Timeout
void kirimDataHTTP(String payloadData) {
  if (WiFi.status() == WL_CONNECTED) {
    HTTPClient http;
    http.begin(serverUrl);
    http.addHeader("Content-Type", "application/x-www-form-urlencoded");
    
    // Timeout 2 detik agar ESP32 tidak hang jika server lambat
    http.setTimeout(2000); 

    int httpResponseCode = http.POST(payloadData);
    
    if (httpResponseCode > 0) {
      Serial.printf("[HTTP] Success, code: %d\n", httpResponseCode);
    } else {
      Serial.printf("[HTTP] Failed, error: %s\n", http.errorToString(httpResponseCode).c_str());
    }
    
    http.end();
  } else {
    Serial.println("[Wi-Fi] Terputus! Mencoba menghubungkan kembali...");
    WiFi.reconnect();
  }
}

void setup() {
  Serial.begin(115200);
  
  pinMode(prox1, INPUT_PULLUP);

  WiFi.begin(ssid, password);
  Serial.print("Menghubungkan ke Wi-Fi");
  while (WiFi.status() != WL_CONNECTED) {
    delay(500);
    Serial.print(".");
  }
  Serial.println("\nWi-Fi Terhubung!");
  Serial.print("IP ESP32: ");
  Serial.println(WiFi.localIP());
}

void loop() {
  // 1. JAGA KONEKSI WI-FI
  if (WiFi.status() != WL_CONNECTED) {
    WiFi.reconnect();
    delay(500);
    return;
  }

  // 2. LOGIKA HEARTBEAT (Tetap Berjalan Walau Pin 18 Menempel ke GND)
  if (millis() - waktu_ping_terakhir >= interval_ping) {
    waktu_ping_terakhir = millis();
    kirimDataHTTP("type=heartbeat");
  }

  // 3. LOGIKA DETEKSI SENSOR PROXIMITY (NON-BLOCKING EDGE DETECTION)
  bool status_pin_sekarang = digitalRead(prox1);

  // Cek apakah terjadi TRANSISI dari HIGH ke LOW (Baru saja tersambung ke GND)
  if (status_pin_sebelumnya == HIGH && status_pin_sekarang == LOW) {
    
    // Filter debounce agar tidak terbaca ganda akibat getaran mekanis
    if (millis() - waktu_bounce_terakhir > jeda_debounce) {
      waktu_bounce_terakhir = millis();
      
      count++;
      waktu_sekarang = millis();
      String jedaText = "";

      // CEK TIMEOUT: Jika jeda objek < 5 menit, hitung normal
      if (count > 1 && (waktu_sekarang - waktu_sebelumnya < BATAS_TIMEOUT)) {
        selisih_waktu = waktu_sekarang - waktu_sebelumnya;
        unsigned long total_detik = selisih_waktu / 1000;
        unsigned long menit = total_detik / 60;
        unsigned long detik = total_detik % 60;
        
        jedaText = String(menit) + "m " + String(detik) + "s";
      } 
      else {
        jedaText = "Hitungan Pertama";
      }

      waktu_sebelumnya = waktu_sekarang;
      
      Serial.println("Kirim Data -> Count: " + String(count) + " | Jeda: " + jedaText);

      // KIRIM DATA HITUNGAN KE SERVER
      String httpRequestData = "count=" + String(count) + "&jeda=" + jedaText;
      kirimDataHTTP(httpRequestData);
      
      waktu_ping_terakhir = millis(); // Reset timer heartbeat
    }
  }

  // Simpan kondisi pin saat ini untuk dibandingkan pada perulangan berikutnya
  status_pin_sebelumnya = status_pin_sekarang;
}