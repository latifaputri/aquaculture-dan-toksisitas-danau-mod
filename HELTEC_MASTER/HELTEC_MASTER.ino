#include <Wire.h>
#include <LiquidCrystal_I2C.h>
#include <OneWire.h>
#include <DallasTemperature.h>
#include <WiFi.h>
#include <PubSubClient.h>
#include "ADS1X15.h"
#include <SPI.h>
#include <SD.h>
#include "RTClib.h"

// ==========================================
// 1. KONFIGURASI WIFI & MQTT BROKER
// ==========================================
const char* ssid     = "inode-A002";
const char* password = "stasrg2024";

// Konfigurasi MQTT Broker
// Ganti dengan domain/IP server broker Anda (misal: "broker.emqx.io", "broker.hivemq.com", atau IP server lokal)
const char* mqtt_server = "broker.emqx.io";
const int   mqtt_port   = 1883;
const char* mqtt_user   = ""; // Kosongkan jika tanpa username
const char* mqtt_pass   = ""; // Kosongkan jika tanpa password
const char* mqtt_topic  = "aquaculture/sensor-data";
const char* device_code = "DEV-9TQZXJVL";

// ==========================================
// 2. DEFINISI PIN & OBJEK
// ==========================================
#define I2C_SDA 41
#define I2C_SCL 42
#define SUHU_PIN 4
#define LED_PIN 20
#define SD_MOSI 5
#define SD_MISO 6
#define SD_SCK 7
#define SD_CS 15

RTC_DS3231 rtc;
LiquidCrystal_I2C lcd(0x27, 16, 2);
ADS1115 adsA(0x48);  // A0: Turb, A1: TDS Standalone, A2: pH
ADS1115 adsB(0x49);  // A0: DO, A1: EC (inc TDSe), A2: ORP
OneWire oneWire(SUHU_PIN);
DallasTemperature sensors(&oneWire);

WiFiClient espClient;
PubSubClient mqttClient(espClient);

// ==========================================
// 3. DATA KALIBRASI (REFERENSI MASTER TERAKHIR)
// ==========================================
// --- pH ---
const float neutralVoltage = 1.550;
const float acidVoltage = 2.500;
const float baseVoltage = 1.150;
const float phSlope = (abs(neutralVoltage - acidVoltage) / 3.0 + abs(neutralVoltage - baseVoltage) / 3.0) / 2.0;

// --- Turbidity ---
const float TURB_CLEAR_V_REF = 4.336;
const float TURB_REAL_V = 3.90;
const float TURB_SENSITIVITY = 25.0;

// --- DO, EC, ORP ---
const float CAL1_V_DO = 1.000;
const float K_VALUE_EC = 1.00;
const float ORP_OFFSET = 1.493;  // Offset yang sudah disesuaikan

// ==========================================
// 4. VARIABEL GLOBAL (VALUE & VOLT)
// ==========================================
float suhuC;
float phVal, phVolt;
float doVal, doVolt;
float ecVal, ecVolt;
float tdsEC, tdsECVolt;       // TDS hasil perhitungan modul EC
float tdsStdVal, tdsStdVolt;  // TDS dari modul standalone
float ntuVal, turbVolt;
float orpVal, orpVolt;

unsigned long lastLCDUpdate = 0;
unsigned long lastMQTTSend = 0;
unsigned long lastSDLog = 0;
unsigned long lastSensorRead = 0;
unsigned long lastMqttReconnect = 0;
int page = 0;

// ================================================================
// 5. FUNGSI FILTER DIGITAL (TRIMMED MEAN)
// ================================================================
double getAvgADC_Safe(ADS1115& ads, int pin) {
  int samples = 40;
  int arr[40];
  long amount = 0;

  for (int i = 0; i < samples; i++) {
    arr[i] = ads.readADC(pin);
    delay(2);
  }

  int maxVal = arr[0];
  int minVal = arr[0];
  for (int i = 1; i < samples; i++) {
    if (arr[i] > maxVal) maxVal = arr[i];
    if (arr[i] < minVal) minVal = arr[i];
    amount += arr[i];
  }

  amount = amount - maxVal - minVal;
  return (double)amount / (samples - 2);
}

// ================================================================
// 6. FUNGSI KONEKSI WIFI & MQTT
// ================================================================
void connectWiFi() {
  Serial.println("\n[SYSTEM] Menghubungkan ke WiFi...");
  lcd.setCursor(0, 0);
  lcd.print("WiFi Connecting ");

  WiFi.begin(ssid, password);

  int timeout = 0;
  while (WiFi.status() != WL_CONNECTED && timeout < 20) {
    delay(500);
    digitalWrite(LED_PIN, !digitalRead(LED_PIN));
    Serial.print(".");
    timeout++;
  }

  if (WiFi.status() == WL_CONNECTED) {
    Serial.println("\n[SYSTEM] WiFi Terhubung!");
    Serial.print("[SYSTEM] IP Address: ");
    Serial.println(WiFi.localIP());
    lcd.clear();
    lcd.print("WiFi Connected  ");
  } else {
    Serial.println("\n[SYSTEM] WiFi Gagal Konek (Timeout)");
    lcd.clear();
    lcd.print("WiFi Offline    ");
  }
}

boolean connectMQTT() {
  Serial.print("[MQTT] Menghubungkan ke broker: ");
  Serial.println(mqtt_server);

  String clientId = "ESP32-Aqua-" + String(device_code) + "-" + String(random(0xffff), HEX);
  boolean connected = false;

  if (strlen(mqtt_user) > 0) {
    connected = mqttClient.connect(clientId.c_str(), mqtt_user, mqtt_pass);
  } else {
    connected = mqttClient.connect(clientId.c_str());
  }

  if (connected) {
    Serial.println("[MQTT] Berhasil Terhubung ke Broker!");
  } else {
    Serial.print("[MQTT] Gagal terhubung, rc=");
    Serial.println(mqttClient.state());
  }

  return connected;
}

// ================================================================
// 7. SETUP UTAMA
// ================================================================
void setup() {
  Serial.begin(115200);
  pinMode(LED_PIN, OUTPUT);

  // Inisialisasi I2C
  Wire.begin(I2C_SDA, I2C_SCL);

  // Inisialisasi LCD
  lcd.init();
  lcd.backlight();
  lcd.setCursor(0, 0);
  lcd.print("System Starting");
  delay(500);

  // Inisialisasi Sensor & ADC
  sensors.begin();
  adsA.begin();
  adsB.begin();

  // Inisialisasi RTC
  if (!rtc.begin(&Wire)) {
    Serial.println("[ERROR] RTC Tidak Terdeteksi!");
    lcd.setCursor(0, 1); 
    lcd.print("RTC Error!      ");
  }

  // Inisialisasi SD Card & Dataset
  SPI.begin(SD_SCK, SD_MISO, SD_MOSI, SD_CS);
  if (!SD.begin(SD_CS)) {
    Serial.println("[ERROR] SD Card Tidak Terdeteksi!");
    lcd.setCursor(0, 1); 
    lcd.print("SD Card Error!  ");
  } else {
    Serial.println("[OK] SD Card Siap.");
    if (!SD.exists("/dataset_toksisitas.csv")) {
      File dataFile = SD.open("/dataset_toksisitas.csv", FILE_WRITE);
      if (dataFile) {
        dataFile.println("Tanggal,Waktu,Tipe,Suhu_C,pH,DO_mgL,Turb_NTU,EC_uS,TDSe_ppm,TDSs_ppm,ORP_mV");
        dataFile.close();
        Serial.println("[OK] File dataset_toksisitas.csv dibuat.");
      }
    }
  }

  delay(1000);
  lcd.clear();
  lcd.setCursor(0, 0);
  lcd.print("Connecting WiFi.");

  // Koneksi WiFi
  connectWiFi();

  // Konfigurasi MQTT
  mqttClient.setServer(mqtt_server, mqtt_port);
  // Buffer diperbesar ke 512 bytes agar muat JSON payload sensor
  mqttClient.setBufferSize(512);

  if (WiFi.status() == WL_CONNECTED) {
    connectMQTT();
  }

  delay(1500);
  lcd.clear();
}

// ================================================================
// 8. FUNGSI PEMBACAAN 7 SENSOR (ONE SENSOR, ONE FUNCTION)
// ================================================================

// [1] SENSOR SUHU (DS18B20)
void readSuhu() {
  sensors.requestTemperatures();
  suhuC = sensors.getTempCByIndex(0);
  if (suhuC < -50) suhuC = 25.0;
}

// [2] SENSOR TURBIDITY (ADS_A Pin A0)
void readTurbidity() {
  adsA.setGain(0);
  delay(10);
  long sum = 0;
  for(int i = 0; i < 30; i++) { sum += adsA.readADC(0); delay(5); }
  turbVolt = (sum / 30.0) * 0.0001875;
  
  float vCalc = turbVolt + (TURB_CLEAR_V_REF - TURB_REAL_V);
  
  if (vCalc >= 4.30) {
    ntuVal = 0.0;
  } else if (turbVolt >= 3.20 && turbVolt <= 3.40) { 
    ntuVal = 0.0; 
  } else {
    ntuVal = (TURB_CLEAR_V_REF - vCalc) * TURB_SENSITIVITY; 
  }
  
  if (ntuVal < 0) ntuVal = 0;
}

// [3] SENSOR PH (ADS_A Pin A2)
void readPH() {
  adsA.setGain(1);
  delay(20);
  phVolt = getAvgADC_Safe(adsA, 2) * 0.000125;

  float compensationFactor = 0.03 * (suhuC - 25.0);

  if (phVolt > neutralVoltage) {
    phVal = 7.0 - ((phVolt - neutralVoltage) / phSlope);
  } else {
    phVal = 7.0 + ((neutralVoltage - phVolt) / phSlope);
  }

  phVal += compensationFactor;
  if (phVal < 0) phVal = 0;
  if (phVal > 14) phVal = 14;
}

// [4] SENSOR TDS STANDALONE (ADS_A Pin A1)
void readTDS_Standalone() {
  adsA.setGain(1);
  delay(10);
  tdsStdVolt = getAvgADC_Safe(adsA, 1) * 0.000125;

  float comp = 1.0 + 0.02 * (suhuC - 25.0);
  float vFinal = tdsStdVolt / comp;
  tdsStdVal = (133.42 * pow(vFinal, 3) - 255.86 * pow(vFinal, 2) + 857.39 * vFinal) * 0.5;
}

// [5] SENSOR DO (ADS_B Pin A0)
void readDO() {
  adsB.setGain(1);
  delay(20);
  doVolt = getAvgADC_Safe(adsB, 0) * 0.000125;

  float doSaturation;
  if (suhuC < 22) doSaturation = 8.7;
  else if (suhuC < 27) doSaturation = 8.2;
  else if (suhuC < 31) doSaturation = 7.6;
  else doSaturation = 7.1;

  doVal = (doVolt / CAL1_V_DO) * doSaturation;
}

// [6] SENSOR EC & TDS DARI EC (ADS_B Pin A1)
void readEC() {
  adsB.setGain(1);
  delay(10);
  ecVolt = getAvgADC_Safe(adsB, 1) * 0.000125;
  tdsECVolt = ecVolt;

  float comp = 1.0 + 0.02 * (suhuC - 25.0);
  float vFinal = ecVolt / comp;

  tdsEC = (133.42 * pow(vFinal, 3) - 255.86 * pow(vFinal, 2) + 857.39 * vFinal) * 0.5 * K_VALUE_EC;
  ecVal = tdsEC * 2.0;
}

// [7] SENSOR ORP (ADS_B Pin A2 - MENGGUNAKAN MODUL PH)
void readORP() {
  adsB.setGain(1);
  delay(10);
  orpVolt = getAvgADC_Safe(adsB, 2) * 0.000125;
  orpVal = (orpVolt - ORP_OFFSET) * 1000.0;
}

// ================================================================
// 9. SERIAL MONITORING
// ================================================================
void serialMonitoring() {
  Serial.printf("Suhu:%.1f | pH:%.2f | DO:%.2f | Turb:%.1f(%.2fV) | EC:%.0f | TDSe:%.0f | TDSs:%.0f | ORP:%.0f | MQTT:%s\n", 
                suhuC, phVal, doVal, ntuVal, turbVolt, ecVal, tdsEC, tdsStdVal, orpVal,
                mqttClient.connected() ? "CONNECTED" : "DISCONNECTED"); 
}

// ================================================================
// 10. LCD PAGING SYSTEM (VALUE & VOLT)
// ================================================================
void updateLCD() {
  lcd.clear();
  switch (page) {
    case 0:  // Page 1: Suhu & pH
      lcd.print("S:");
      lcd.print(suhuC, 1);
      lcd.print(" pH:");
      lcd.print(phVal, 1);
      lcd.setCursor(0, 1);
      lcd.print("VpH:");
      lcd.print(phVolt, 3);
      page = 1;
      break;

    case 1:  // Page 2: DO & Turbidity
      lcd.print("DO:");
      lcd.print(doVal, 1);
      lcd.print(" T:");
      lcd.print(ntuVal, 0);
      lcd.setCursor(0, 1);
      lcd.print("VDO:");
      lcd.print(doVolt, 2);
      lcd.print(" VT:");
      lcd.print(turbVolt, 2);
      page = 2;
      break;

    case 2:  // Page 3: EC & TDS dari EC (TDSe)
      lcd.print("EC:");
      lcd.print(ecVal, 0);
      lcd.print(" uS");
      lcd.setCursor(0, 1);
      lcd.print("TDSe:");
      lcd.print(tdsEC, 0);
      lcd.print(" V:");
      lcd.print(ecVolt, 2);
      page = 3;
      break;

    case 3:  // Page 4: TDS Standalone (TDSs) & ORP
      lcd.print("TDSs:");
      lcd.print(tdsStdVal, 0);
      lcd.setCursor(0, 1);
      lcd.print("ORP:");
      lcd.print(orpVal, 0);
      lcd.print(" V:");
      lcd.print(orpVolt, 2);
      lcd.setCursor(11, 0);
      lcd.print("V:");
      lcd.print(tdsStdVolt, 1);
      page = 4;
      break;

    case 4:  // Page 5: Status Jaringan
      lcd.print("WiFi:");
      lcd.print(WiFi.status() == WL_CONNECTED ? "ON " : "OFF");
      lcd.print(" MQ:");
      lcd.print(mqttClient.connected() ? "ON " : "OFF");
      lcd.setCursor(0, 1);
      lcd.print("STAS-RG ONLINE  ");
      page = 0;
      break;
  }
}

// ================================================================
// 11. FUNGSI KIRIM DATA VIA MQTT (PENGGANTI HTTP)
// ================================================================
void sendToMQTT() {
  if (WiFi.status() != WL_CONNECTED) {
    Serial.println("[MQTT] WiFi terputus. Batal kirim.");
    return;
  }

  if (!mqttClient.connected()) {
    Serial.println("[MQTT] Belum terhubung ke broker. Mencoba sambung...");
    if (!connectMQTT()) {
      return;
    }
  }

  // Siapkan format JSON persis sesuai kebutuhan database & web Laravel
  String payload = "{";
  payload += "\"device_code\":\"" + String(device_code) + "\",";
  payload += "\"env_temperature\":0.00,";
  payload += "\"water_temperature\":" + String(suhuC, 2) + ",";
  payload += "\"ph\":" + String(phVal, 2) + ",";
  payload += "\"dissolved_oxygen\":" + String(doVal, 2) + ",";
  payload += "\"turbidity_ntu\":" + String(ntuVal, 2) + ",";
  payload += "\"ec_s_m\":" + String(ecVal, 0) + ",";
  payload += "\"tds_ppm\":" + String(tdsStdVal, 0) + ",";
  payload += "\"tds_ec_mod\":" + String(tdsEC, 0) + ",";
  payload += "\"orp_mv\":" + String(orpVal, 2) + ",";
  payload += "\"risk_level\":0.00";
  payload += "}";

  boolean published = mqttClient.publish(mqtt_topic, payload.c_str());

  if (published) {
    Serial.printf("[MQTT] Berhasil Publish ke [%s]!\n[MQTT] Payload: %s\n", mqtt_topic, payload.c_str());
  } else {
    Serial.println("[MQTT] Gagal publish data! Periksa koneksi broker atau ukuran buffer.");
  }
}

// ================================================================
// 11.5 FUNGSI DATA LOGGER SD CARD (ML DATASET FORMAT)
// ================================================================
void logToSD_Full() {
  File dataFile = SD.open("/dataset_toksisitas.csv", FILE_APPEND);

  if (dataFile) {
    DateTime now = rtc.now();

    char dateStr[12];
    sprintf(dateStr, "%04d/%02d/%02d", now.year(), now.month(), now.day());

    char timeStr[10];
    sprintf(timeStr, "%02d:%02d:%02d", now.hour(), now.minute(), now.second());

    // BARIS 1: VALUE
    dataFile.printf("%s,%s,VALUE,", dateStr, timeStr);
    dataFile.print(suhuC, 2);     dataFile.print(",");
    dataFile.print(phVal, 2);     dataFile.print(",");
    dataFile.print(doVal, 2);     dataFile.print(",");
    dataFile.print(ntuVal, 2);    dataFile.print(",");
    dataFile.print(ecVal, 0);     dataFile.print(",");
    dataFile.print(tdsEC, 0);     dataFile.print(",");
    dataFile.print(tdsStdVal, 0); dataFile.print(",");
    dataFile.println(orpVal, 0);

    // BARIS 2: VOLT
    dataFile.printf("%s,%s,VOLT,", dateStr, timeStr);
    dataFile.print("0.00,");
    dataFile.print(phVolt, 3);     dataFile.print(",");
    dataFile.print(doVolt, 3);     dataFile.print(",");
    dataFile.print(turbVolt, 3);   dataFile.print(",");
    dataFile.print(ecVolt, 3);     dataFile.print(",");
    dataFile.print(ecVolt, 3);     dataFile.print(",");
    dataFile.print(tdsStdVolt, 3); dataFile.print(",");
    dataFile.println(orpVolt, 3);

    dataFile.close();
    Serial.println("[SD CARD] 2 Baris (Value & Volt) berhasil masuk ke dataset_toksisitas.csv!");
  } else {
    Serial.println("[SD CARD] Error: Gagal membuka dataset_toksisitas.csv");
  }
}

// ======================================================
// 12. MAIN LOOP
// ======================================================
void loop() {
  unsigned long currentMillis = millis();

  // 0. Penanganan Koneksi MQTT & WiFi (Non-Blocking)
  if (WiFi.status() == WL_CONNECTED) {
    if (!mqttClient.connected()) {
      if (currentMillis - lastMqttReconnect >= 5000) {
        lastMqttReconnect = currentMillis;
        connectMQTT();
      }
    } else {
      mqttClient.loop();
    }
  } else {
    // Jika WiFi terputus, coba reconnect tanpa hang
    WiFi.reconnect();
  }

  // 1. Baca Sensor (Tiap 1 Detik)
  if (currentMillis - lastSensorRead >= 1000) {
    readSuhu();
    readTurbidity();
    readPH();
    readTDS_Standalone();
    readDO();
    readEC();
    readORP();
    lastSensorRead = currentMillis;
  }

  // 2. Update LCD & Serial Monitor (Tiap 2.5 Detik)
  if (currentMillis - lastLCDUpdate >= 2500) {
    serialMonitoring();
    updateLCD();
    lastLCDUpdate = currentMillis;
    digitalWrite(LED_PIN, !digitalRead(LED_PIN));
  }

  // 3. Kirim ke MQTT Broker (Tiap 15 Detik)
  if (currentMillis - lastMQTTSend >= 15000) {
    sendToMQTT();
    lastMQTTSend = currentMillis;
  }

  // 4. Log ke SD Card (Tiap 60 Detik / 1 Menit)
  if (currentMillis - lastSDLog >= 60000) {
    logToSD_Full();
    lastSDLog = currentMillis;
  }
}
