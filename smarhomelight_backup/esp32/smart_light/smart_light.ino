#include <WiFi.h>
#include <HTTPClient.h>
#include <Preferences.h>

// ==================== CONFIG ====================
// IMPORTANT: SERVER_HOST must be an IP/hostname the ESP32 can actually reach.
// If the ESP32 and the web server are on different networks, use a public
// hostname or a public IP. Do NOT use "localhost" or "127.0.0.1".
const char* WIFI_SSID = "South_Borders_69";
const char* WIFI_PASS = "KuyaAike2025";

const char* SERVER_HOST = "192.168.0.102";   // <-- CHANGE TO YOUR SERVER'S LAN IP OR PUBLIC HOSTNAME
const int   SERVER_PORT = 80;
const char* BASE_PATH   = "/smarhomelight_backup1";
const char* DEVICE_KEY  = "b377d2261f0ffa8679d54301120659cf";
const char* FIRMWARE_VER = "2.7.2";

// ---- Pins ----
const uint8_t PIN_RELAY = 26;
const uint8_t PIN_LDR   = 34;

// ---- LDR / threshold ----
const int LDR_THRESHOLD  = 1200;
const int LDR_HYSTERESIS = 150;

// true  => LOW  ADC value means DARK
// false => HIGH ADC value means DARK
const bool LDR_DARK_IS_LOW = false;

// true  => relay active-LOW (LOW = bulb ON)
const bool RELAY_ACTIVE_LOW = true;

// ---- Timing ----
const unsigned long LDR_INTERVAL_MS  = 500;
const unsigned long POLL_INTERVAL_MS = 5000;
const unsigned long HB_INTERVAL_MS   = 15000;
const unsigned long WIFI_RETRY_MS    = 10000;
const int           HTTP_TIMEOUT_MS  = 4000;

// ==================== STATE ====================
int     g_ldr        = 0;
bool    g_dark       = false;
bool    g_lightOn    = false;
int     g_brightness = 100;
String  g_opMode     = "auto";

unsigned long tLdr = 0, tPoll = 0, tHb = 0, tWifi = 0;
bool g_heartbeatPending = false;

// Persistent command deduplication using Preferences (survives restart)
Preferences prefs;
unsigned long g_lastCmdId = 0;   // last command id we executed

// ==================== RELAY ====================
inline int relayOnLevel()  { return RELAY_ACTIVE_LOW ? LOW  : HIGH; }
inline int relayOffLevel() { return RELAY_ACTIVE_LOW ? HIGH : LOW;  }

void applyRelay(bool on) {
  digitalWrite(PIN_RELAY, on ? relayOnLevel() : relayOffLevel());
}

void setLight(bool on, int brightness, bool fromAuto) {
  if (on == g_lightOn && brightness == g_brightness && !fromAuto) return;
  if (on != g_lightOn) {
    g_lightOn = on;
    applyRelay(on);
  }
  g_brightness = brightness;
}

// ==================== JSON HELPERS ====================
// The poll response is small and flat enough to parse without an external
// JSON library. These helpers only understand the fields this API returns.
static int jsonSkipSpace(const String &s, int pos) {
  while (pos < (int)s.length() && (s[pos] == ' ' || s[pos] == '\n' || s[pos] == '\r' || s[pos] == '\t')) pos++;
  return pos;
}

static int jsonFindValue(const String &s, const char *key, int start = 0) {
  String needle = String("\"") + key + "\"";
  int keyPos = s.indexOf(needle, start);
  if (keyPos < 0) return -1;
  int colon = s.indexOf(':', keyPos + needle.length());
  if (colon < 0) return -1;
  return jsonSkipSpace(s, colon + 1);
}

static int jsonMatchBracket(const String &s, int openPos, char openCh, char closeCh) {
  int depth = 0;
  bool inString = false;
  bool escaped = false;
  for (int i = openPos; i < (int)s.length(); i++) {
    char c = s[i];
    if (inString) {
      if (escaped) escaped = false;
      else if (c == '\\') escaped = true;
      else if (c == '"') inString = false;
    } else {
      if (c == '"') inString = true;
      else if (c == openCh) depth++;
      else if (c == closeCh) {
        depth--;
        if (depth == 0) return i;
      }
    }
  }
  return -1;
}

static bool jsonMemberSpan(const String &s, const char *key, int &start, int &end) {
  int pos = jsonFindValue(s, key, 0);
  if (pos < 0) return false;
  pos = jsonSkipSpace(s, pos);
  if (pos >= (int)s.length()) return false;

  char openCh = s[pos];
  char closeCh = 0;
  if (openCh == '{') closeCh = '}';
  else if (openCh == '[') closeCh = ']';
  else return false;

  int closePos = jsonMatchBracket(s, pos, openCh, closeCh);
  if (closePos < 0) return false;
  start = pos;
  end = closePos + 1;
  return true;
}

static String jsonMemberObject(const String &s, const char *key) {
  int start = 0, end = 0;
  if (!jsonMemberSpan(s, key, start, end)) return "";
  return s.substring(start, end);
}

static String jsonStringValue(const String &s, int pos) {
  if (pos < 0) return "";
  pos = jsonSkipSpace(s, pos);
  if (pos >= (int)s.length() || s[pos] != '"') return "";
  pos++;
  String out;
  bool escaped = false;
  for (; pos < (int)s.length(); pos++) {
    char c = s[pos];
    if (escaped) {
      if (c == 'n') out += '\n';
      else if (c == 'r') out += '\r';
      else if (c == 't') out += '\t';
      else out += c;
      escaped = false;
    } else if (c == '\\') {
      escaped = true;
    } else if (c == '"') {
      break;
    } else {
      out += c;
    }
  }
  return out;
}

static long jsonNumberValue(const String &s, const char *key, long fallback = 0, int start = 0) {
  int pos = jsonFindValue(s, key, start);
  if (pos < 0) return fallback;
  pos = jsonSkipSpace(s, pos);
  bool neg = false;
  if (pos < (int)s.length() && s[pos] == '-') { neg = true; pos++; }
  long value = 0;
  bool any = false;
  while (pos < (int)s.length() && s[pos] >= '0' && s[pos] <= '9') {
    value = value * 10 + (s[pos] - '0');
    any = true;
    pos++;
  }
  return any ? (neg ? -value : value) : fallback;
}

static int jsonOnOffValue(const String &s, const char *key, int fallback) {
  int pos = jsonFindValue(s, key, 0);
  if (pos < 0) return fallback;
  pos = jsonSkipSpace(s, pos);
  if (pos >= (int)s.length()) return fallback;
  if (s[pos] == 't') return 1;
  if (s[pos] == 'f') return 0;
  return (int)jsonNumberValue(s, key, fallback);
}

static int jsonLastKeyPos(const String &s, const char *key) {
  String needle = String("\"") + key + "\"";
  int pos = -1;
  int found = -1;
  while ((pos = s.indexOf(needle, pos + 1)) >= 0) found = pos;
  return found;
}

static int clampValue(int value, int minValue, int maxValue) {
  if (value < minValue) return minValue;
  if (value > maxValue) return maxValue;
  return value;
}

// ==================== URL / WiFi HELPERS ====================
String baseUrl() {
  String u = "http://";
  u += SERVER_HOST;
  if (SERVER_PORT != 80) { u += ":"; u += String(SERVER_PORT); }
  u += BASE_PATH;
  return u;
}

const char* wifiStatusName(wl_status_t s) {
  switch (s) {
    case WL_IDLE_STATUS:     return "IDLE";
    case WL_NO_SSID_AVAIL:   return "NO_SSID";
    case WL_SCAN_COMPLETED:  return "SCAN_COMPLETED";
    case WL_CONNECTED:       return "CONNECTED";
    case WL_CONNECT_FAILED:  return "CONNECT_FAILED";
    case WL_CONNECTION_LOST: return "CONNECTION_LOST";
    case WL_DISCONNECTED:    return "DISCONNECTED";
    default:                 return "UNKNOWN";
  }
}

void ensureWifi() {
  if (WiFi.status() == WL_CONNECTED) return;
  unsigned long now = millis();
  if (now - tWifi < WIFI_RETRY_MS) return;
  tWifi = now;

  wl_status_t st = WiFi.status();
  Serial.printf("[WiFi] retry (last=%d %s)\n", (int)st, wifiStatusName(st));
  g_heartbeatPending = true;

  WiFi.disconnect(false);
  delay(20);
  WiFi.begin(WIFI_SSID, WIFI_PASS);
}

void doPoll();
void doHeartbeat(bool force);
void doCommandAck(unsigned long commandId, const char* status, const char* error = "");
void doBlink();
void handleSerial();

// ==================== COMMAND HELPERS ====================
void saveLastCmdId() {
  prefs.begin("light", false);
  prefs.putULong("lastCmdId", g_lastCmdId);
  prefs.end();
}

void saveOpMode() {
  prefs.begin("light", false);
  prefs.putString("opMode", g_opMode);
  prefs.end();
}

void applySetStatePayload(const String &payload) {
  bool hasOn = jsonFindValue(payload, "is_on", 0) >= 0;
  int wantOn = hasOn ? jsonOnOffValue(payload, "is_on", g_lightOn ? 1 : 0)
                     : (g_lightOn ? 1 : 0);
  int brightness = (int)jsonNumberValue(payload, "brightness", g_brightness);
  brightness = clampValue(brightness, 0, 100);
  wantOn = clampValue(wantOn, 0, 1);

  setLight(wantOn == 1, brightness, false);
  Serial.printf("[CMD] set_state -> %s brightness=%d\n", wantOn ? "ON" : "OFF", brightness);
  g_heartbeatPending = true;
}

void processCommandObject(const String &cmdObj) {
  unsigned long commandId = (unsigned long)jsonNumberValue(cmdObj, "id", 0);
  String command = jsonStringValue(cmdObj, jsonFindValue(cmdObj, "command", 0));
  String payload = jsonMemberObject(cmdObj, "payload");
  bool alreadyExecuted = commandId > 0 && commandId <= g_lastCmdId;
  bool ok = true;

  if (commandId == 0) return;

  if (!alreadyExecuted) {
    if (command == "set_state") {
      applySetStatePayload(payload);
      g_lastCmdId = commandId;
      saveLastCmdId();
    } else if (command == "test") {
      doBlink();
      g_lastCmdId = commandId;
      saveLastCmdId();
    } else {
      ok = false;
      Serial.printf("[CMD] unknown command: %s\n", command.c_str());
    }
  }

  // Re-ACK old 'sent' commands too. If the first ACK was lost, the server
  // returns the command again; the dedup check above prevents re-applying it.
  doCommandAck(commandId, ok ? "success" : "failed");
}

bool processCommands(const String &body) {
  int arrStart = 0, arrEnd = 0;
  if (!jsonMemberSpan(body, "commands", arrStart, arrEnd)) return false;

  String commandsJson = body.substring(arrStart, arrEnd);
  int openPos = commandsJson.indexOf('[');
  int closePos = openPos >= 0 ? jsonMatchBracket(commandsJson, openPos, '[', ']') : -1;
  if (openPos < 0 || closePos < 0) return false;

  bool found = false;
  int pos = openPos + 1;
  while (pos < closePos) {
    int objStart = commandsJson.indexOf('{', pos);
    if (objStart < 0 || objStart >= closePos) break;
    int objEnd = jsonMatchBracket(commandsJson, objStart, '{', '}');
    if (objEnd < 0 || objEnd > closePos) break;

    String cmdObj = commandsJson.substring(objStart, objEnd + 1);
    processCommandObject(cmdObj);
    found = true;
    pos = objEnd + 1;
  }
  return found;
}

void applyDesiredState(const String &body) {
  String desired = jsonMemberObject(body, "desired");
  if (desired.length() == 0) return;

  bool hasOn = jsonFindValue(desired, "is_on", 0) >= 0;
  int wantOn = hasOn ? jsonOnOffValue(desired, "is_on", g_lightOn ? 1 : 0)
                     : (g_lightOn ? 1 : 0);
  int brightness = (int)jsonNumberValue(desired, "brightness", g_brightness);
  brightness = clampValue(brightness, 0, 100);
  wantOn = clampValue(wantOn, 0, 1);

  if (wantOn != (g_lightOn ? 1 : 0) || brightness != g_brightness) {
    setLight(wantOn == 1, brightness, false);
    Serial.printf("[POLL] desired -> %s brightness=%d\n", wantOn ? "ON" : "OFF", brightness);
    g_heartbeatPending = true;
  }
}

String pollOpMode(const String &body) {
  int keyPos = jsonLastKeyPos(body, "op_mode");
  if (keyPos < 0) return "";
  int colon = body.indexOf(':', keyPos);
  if (colon < 0) return "";
  String mode = jsonStringValue(body, colon + 1);
  if (mode == "auto" || mode == "manual" || mode == "schedule") return mode;
  return "";
}

// ==================== SETUP ====================
void setup() {
  Serial.begin(115200);
  delay(300);

  pinMode(PIN_RELAY, OUTPUT);
  pinMode(PIN_LDR, INPUT);
  applyRelay(false);
  g_lightOn = false;

  analogReadResolution(12);

  // Load last executed command ID and operating mode, defaults if not set.
  prefs.begin("light", false);
  g_lastCmdId = prefs.getULong("lastCmdId", 0);
  String savedMode = prefs.getString("opMode", "");
  if (savedMode == "auto" || savedMode == "manual" || savedMode == "schedule") {
    g_opMode = savedMode;
  }
  prefs.end();

  Serial.println();
  Serial.println("========================================");
  Serial.println(" Smart Home Light - Living Room");
  Serial.printf(" Firmware: %s\n", FIRMWARE_VER);
  Serial.printf(" Mode: %s\n", g_opMode.c_str());
  Serial.println("========================================");
  Serial.printf(" LDR pin: GPIO %u  Relay pin: GPIO %u\n", PIN_LDR, PIN_RELAY);
  Serial.printf(" Relay active: %s\n", RELAY_ACTIVE_LOW ? "LOW (LOW=ON)" : "HIGH (HIGH=ON)");
  Serial.printf(" LDR polarity: %s\n", LDR_DARK_IS_LOW ? "LOW=dark" : "HIGH=dark");
  Serial.printf(" Threshold=%d +/- %d  (deadband %d..%d)\n",
                LDR_THRESHOLD, LDR_HYSTERESIS,
                LDR_THRESHOLD - LDR_HYSTERESIS,
                LDR_THRESHOLD + LDR_HYSTERESIS);

  WiFi.mode(WIFI_STA);
  WiFi.setAutoReconnect(true);
  WiFi.begin(WIFI_SSID, WIFI_PASS);
  Serial.printf("[WiFi] connecting to %s ...\n", WIFI_SSID);

  unsigned long t0 = millis();
  while (WiFi.status() != WL_CONNECTED && millis() - t0 < 8000) {
    delay(250); Serial.print(".");
  }
  Serial.println();
  if (WiFi.status() == WL_CONNECTED) {
    Serial.printf("[WiFi] connected, IP: %s\n", WiFi.localIP().toString().c_str());
    g_heartbeatPending = true;
  } else {
    Serial.println("[WiFi] not connected yet - LDR auto still runs offline.");
  }
  Serial.println("Commands: status | calibrate | testldr | scan");
  Serial.println("  (All light control via website - Serial is debug only)");
}

// ==================== MAIN LOOP ====================
void loop() {
  unsigned long now = millis();

  // ---- 1) LDR sample every 500 ms ----
  if (now - tLdr >= LDR_INTERVAL_MS) {
    tLdr = now;

    long sum = 0;
    for (int i = 0; i < 8; i++) { sum += analogRead(PIN_LDR); delay(4); }
    g_ldr = (int)(sum / 8);

    int hi = LDR_THRESHOLD + LDR_HYSTERESIS;
    int lo = LDR_THRESHOLD - LDR_HYSTERESIS;

    // Hysteresis
    if (LDR_DARK_IS_LOW) {
      if (g_dark) g_dark = (g_ldr < hi);
      else        g_dark = (g_ldr < lo);
    } else {
      if (g_dark) g_dark = (g_ldr > lo);
      else        g_dark = (g_ldr > hi);
    }

    if (g_opMode == "auto") {
      // ---- AUTO: dark => ON, bright => OFF ----
      bool want = g_dark;
      if (want != g_lightOn) {
        setLight(want, 100, true);
        Serial.printf("[AUTO] %d %s -> relay %s\n",
                      g_ldr, g_dark ? "DARK" : "BRIGHT",
                      want ? "ON" : "OFF");
        g_heartbeatPending = true;
      }
    } else {
      Serial.printf("[LDR] %d %s | mode=%s (LDR ignored) | relay=%s | wifi=%s\n",
                    g_ldr, g_dark ? "DARK" : "BRIGHT",
                    g_opMode.c_str(),
                    g_lightOn ? "ON" : "OFF",
                    WiFi.status() == WL_CONNECTED ? "UP" : "DOWN");
    }

    // Range warning para mahibalo ka kung wiring issue
    const char* warn = "";
    if (g_ldr < 100)       warn = " WARNING: reading too low - check wiring";
    else if (g_ldr > 4000) warn = " WARNING: reading too high - check wiring";

    Serial.printf("[LDR] %d %s | thr=%d..%d | relay=%s (GPIO%d=%d) | wifi=%s%s\n",
                  g_ldr, g_dark ? "DARK" : "BRIGHT",
                  lo, hi,
                  g_lightOn ? "ON" : "OFF",
                  PIN_RELAY, digitalRead(PIN_RELAY),
                  WiFi.status() == WL_CONNECTED ? "UP" : "DOWN",
                  warn);
  }

  // ---- 2) WiFi reconnect ----
  ensureWifi();

  // ---- 3) Deferred heartbeat ----
  if (g_heartbeatPending && WiFi.status() == WL_CONNECTED) {
    g_heartbeatPending = false;
    doHeartbeat(true);
  }

  // ---- 4) Poll every 5 s ----
  if (now - tPoll >= POLL_INTERVAL_MS) {
    tPoll = now;
    if (WiFi.status() == WL_CONNECTED) doPoll();
  }

  // ---- 5) Heartbeat every 15 s ----
  if (now - tHb >= HB_INTERVAL_MS) {
    tHb = now;
    if (WiFi.status() == WL_CONNECTED) doHeartbeat(false);
  }

  handleSerial();
  yield();
}

// ==================== TEST BLINK ====================
void doBlink() {
  Serial.println("[TEST] blinking relay");
  bool was = g_lightOn;
  int  bri = g_brightness;
  for (int i = 0; i < 4; i++) {
    setLight(!was, 100, false); delay(300);
    setLight(was, bri, false);  delay(300);
  }
  setLight(was, bri, false);
}

// ==================== POLL ====================
void doPoll() {
  HTTPClient http;
  http.setTimeout(HTTP_TIMEOUT_MS);
  String url = baseUrl() + "/api/device_poll.php?key=" + String(DEVICE_KEY)
    + "&ldr=" + String(g_ldr)
    + "&room_dark=" + String(g_dark ? 1 : 0)
    + "&rssi=" + String(WiFi.RSSI())
    + "&ip=" + WiFi.localIP().toString();

  if (!http.begin(url)) { Serial.println("[POLL] begin failed"); return; }
  int code = http.GET();
  if (code != 200) {
    Serial.printf("[POLL] HTTP %d\n", code);
    http.end();
    return;
  }
  String body = http.getString();
  http.end();

  // Operating mode is authoritative on the backend. The top-level op_mode is
  // the last occurrence in the response (the desired object also carries one).
  String mode = pollOpMode(body);
  if (mode.length() > 0 && mode != g_opMode) {
    Serial.printf("[MODE] %s -> %s\n", g_opMode.c_str(), mode.c_str());
    g_opMode = mode;
    saveOpMode();
    g_heartbeatPending = true;
  }

  processCommands(body);

  // In Auto mode the local LDR decision owns the relay. In Manual/Schedule
  // the backend desired state is authoritative and is applied after any
  // queued command has been handled.
  if (g_opMode != "auto") {
    applyDesiredState(body);
  }
}

// ==================== HEARTBEAT ====================
void doHeartbeat(bool force) {
  static unsigned long lastOk = 0;
  if (!force && millis() - lastOk < 5000) return;

  HTTPClient http;
  http.setTimeout(HTTP_TIMEOUT_MS);
  String url = baseUrl() + "/api/device_heartbeat.php";
  if (!http.begin(url)) { Serial.println("[HB] begin failed"); return; }
  http.addHeader("Content-Type", "application/json");

  String j = "{";
  j += "\"key\":\"" + String(DEVICE_KEY) + "\",";
  j += "\"ldr\":" + String(g_ldr) + ",";
  j += "\"room_dark\":" + String(g_dark ? 1 : 0) + ",";
  j += "\"is_on\":" + String(g_lightOn ? 1 : 0) + ",";
  j += "\"brightness\":" + String(g_brightness) + ",";
  j += "\"r\":255,\"g\":214,\"b\":175,\"mode\":\"white\",";
  j += "\"auto\":" + String(g_opMode == "auto" ? 1 : 0) + ",";
  j += "\"rssi\":" + String(WiFi.RSSI()) + ",";
  j += "\"ip\":\"" + WiFi.localIP().toString() + "\",";
  j += "\"firmware\":\"" + String(FIRMWARE_VER) + "\",";
  j += "\"free_heap\":" + String(ESP.getFreeHeap()) + ",";
  j += "\"uptime_s\":" + String(millis() / 1000);
  j += "}";

  int code = http.POST(j);
  if (code == 200) {
    lastOk = millis();
    Serial.println("[HB] ok");
  } else {
    Serial.printf("[HB] HTTP %d\n", code);
  }
  http.end();
}

// Send command acknowledgment to the server.
// The ESP32 calls this after executing a commanded action.
void doCommandAck(unsigned long commandId, const char* status, const char* error) {
  HTTPClient http;
  http.setTimeout(HTTP_TIMEOUT_MS);
  String url = String("http://") + SERVER_HOST + ":" + String(SERVER_PORT) + BASE_PATH + "/api/device_command_ack.php";

  if (!http.begin(url)) {
    Serial.println("[ACK] begin failed");
    return;
  }
  http.addHeader("Content-Type", "application/x-www-form-urlencoded");

  String body = "key=" + String(DEVICE_KEY);
  body += "&command_id=" + String(commandId);
  body += "&status=" + String(status);
  if (error && strlen(error) > 0) {
    body += "&error=" + String(error);
  }

  int httpCode = http.POST(body);
  if (httpCode == 200) {
    Serial.printf("[ACK] command_id=%lu status=%s\n", commandId, status);
  } else {
    Serial.printf("[ACK] command_id=%lu HTTP %d\n", commandId, httpCode);
  }
  http.end();
}

// ==================== CALIBRATION HELPER ====================
void runCalibrate() {
  Serial.println();
  Serial.println("========================================");
  Serial.println(" CALIBRATION");
  Serial.println("========================================");
  Serial.println(" Cover and uncover the LDR while this runs.");
  Serial.println(" 10 seconds total - 20 samples...\n");

  int mn = 4095, mx = 0;
  for (int i = 0; i < 20; i++) {
    int v = analogRead(PIN_LDR);
    if (v < mn) mn = v;
    if (v > mx) mx = v;
    Serial.printf("  [%02d] %4d  (min=%d  max=%d)\n", i + 1, v, mn, mx);
    delay(500);
  }

  int span = mx - mn;
  Serial.println();
  Serial.println("----------------------------------------");
  Serial.printf(" MIN: %d\n", mn);
  Serial.printf(" MAX: %d\n", mx);
  Serial.printf(" SPAN: %d\n", span);

  if (span < 200) {
    Serial.println();
    Serial.println(" WARNING: SPAN IS TOO SMALL (<200)!");
    Serial.println(" Possible hardware issue:");
    Serial.println("  - LDR is not connected to GPIO 34");
    Serial.println("  - LDR module is using DO instead of AO");
    Serial.println("  - LDR itself is damaged");
    Serial.println("  - Wire is loose or shorted to GND");
    Serial.println("========================================");
    return;
  }

  int suggestedThr  = (mn + mx) / 2;
  int suggestedHyst = span / 10;

  Serial.println();
  Serial.println("========================================");
  Serial.println(" VALUES TO SET IN CODE:");
  Serial.println("========================================");
  Serial.printf(" const int LDR_THRESHOLD  = %d;\n", suggestedThr);
  Serial.printf(" const int LDR_HYSTERESIS = %d;\n", suggestedHyst);
  Serial.println();
  Serial.println(" DARK direction:");
  Serial.println("  - If DARK reading = MIN, set LDR_DARK_IS_LOW = true");
  Serial.println("  - If DARK reading = MAX, set LDR_DARK_IS_LOW = false");
  Serial.println("========================================");
  Serial.println();
}

// ==================== SERIAL COMMANDS (READ-ONLY / DEBUG ONLY) ====================
void handleSerial() {
  if (!Serial.available()) return;
  String s = Serial.readStringUntil('\n');
  s.trim(); s.toLowerCase();

  if (s == "status") {
    Serial.printf("LDR=%d %s light=%s mode=%s | wifi=",
                  g_ldr, g_dark ? "DARK" : "BRIGHT",
                  g_lightOn ? "ON" : "OFF", g_opMode.c_str());
    if (WiFi.status() == WL_CONNECTED) {
      Serial.printf("UP %s rssi=%ddBm\n",
                    WiFi.localIP().toString().c_str(), WiFi.RSSI());
    } else {
      Serial.printf("DOWN %s\n", wifiStatusName(WiFi.status()));
    }
    Serial.printf("  lastCmdId=%lu\n", g_lastCmdId);
  }
  else if (s == "calibrate") {
    runCalibrate();
  }
  else if (s == "testldr") {
    Serial.println();
    Serial.println("=== LDR READOUT (relay not changed) ===");
    Serial.println("Cover / uncover the LDR. Type anything to stop.\n");
    for (int i = 0; i < 30; i++) {
      if (Serial.available()) { Serial.read(); break; }
      long sum = 0;
      for (int j = 0; j < 8; j++) { sum += analogRead(PIN_LDR); delay(4); }
      int v = sum / 8;
      const char* warn = "";
      if (v < 100)       warn = "  WARNING: too low";
      else if (v > 4000) warn = "  WARNING: too high";
      Serial.printf("LDR = %4d%s\n", v, warn);
      delay(500);
    }
    Serial.println("=== END ===\n");
  }
  else if (s == "scan") {
    int n = WiFi.scanNetworks();
    Serial.printf("%d networks:\n", n);
    for (int i = 0; i < n; i++) {
      Serial.printf("  %s %ddBm %s\n",
                    WiFi.SSID(i).c_str(), WiFi.RSSI(i),
                    WiFi.SSID(i) == WIFI_SSID ? "<< MATCH" : "");
    }
  }
  else if (s == "help" || s == "?") {
    Serial.println("Serial commands (DEBUG ONLY - control via website):");
    Serial.println("  status    - show LDR, relay, mode, WiFi");
    Serial.println("  calibrate - run LDR calibration");
    Serial.println("  testldr   - read LDR for 15 seconds");
    Serial.println("  scan      - scan WiFi networks");
    Serial.println("  help      - show this help");
  }
  else if (s.length() > 0) {
    Serial.printf("[SERIAL] unknown command: '%s' - use 'help'\n", s.c_str());
  }
}
