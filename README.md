# Reels Studio — YZ destekli Instagram içerik üretici

Laravel 13 API + Vue 3 arayüz (tek proje). Örnek tasarımına göre **Reels videoları** (9:16 MP4) ve **carousel** gönderileri (4:5 JPG) üretir.

## Nasıl çalışır?

1. **Şablon**: Örnek tasarım görselini yüklersin → Claude görseli inceler, renkleri, yazı tipini, metin yerleşimini, kutu stilini ve görsel tarzını çıkarır. Her şeyi elle de düzenleyebilirsin. Canlı önizleme, videoyu üreten motorla aynı şekilde çizilir.
2. **İçerik**: Konuyu yazarsın (ya da "Fikir üretici"den seçersin) → Claude senaryoyu, ekran metinlerini, seslendirme metnini, açıklamayı ve hashtag'leri yazar.
3. **Görseller**: Her sahne için OpenAI gpt-image ile dikey arka plan üretilir.
4. **Seslendirme (opsiyonel)**: OpenAI TTS ile Türkçe seslendirme yapılır; sahne süreleri sese göre ayarlanır.
5. **Render**: GD ile tasarım katmanı çizilir, FFmpeg ile Ken Burns hareketi, geçişler, müzik ve seslendirme birleştirilip Instagram uyumlu MP4 üretilir (H.264, 1080x1920, 30fps, AAC).

Sonrasında sahne metinlerini, açıklamayı ve şablonu değiştirip **yeniden render** edebilir ya da tek bir sahnenin görselini yeniletebilirsin. Yalnızca eksik olan parçalar yeniden üretildiği için API maliyeti düşük kalır.

## Kurulum

Gerekenler: PHP 8.4+ (GD eklentisiyle), Composer, Node 20+ ve FFmpeg (`brew install ffmpeg`).

```bash
composer install && npm install
cp .env.example .env && php artisan key:generate   # .env zaten varsa atla
php artisan migrate
php artisan storage:link
```

`.env` içinde:

```
ANTHROPIC_API_KEY=...      # Claude: senaryo, tasarım analizi, fikirler
OPENAI_API_KEY=...         # gpt-image görseller + TTS seslendirme
AI_FAKE=false              # true: API çağırmadan sahte veriyle hattı dener
```

## Çalıştırma

```bash
composer dev
```

Bu komut web sunucusunu (http://localhost:8000), kuyruk işçisini ve Vite'ı birlikte başlatır. Video üretimi kuyrukta çalıştığı için işçinin açık olması gerekir.

Ayrı ayrı başlatmak istersen:

```bash
php artisan serve
php artisan queue:work --timeout=1800
npm run dev        # ya da bir kez: npm run build
```

### Kod ya da `.env` değişince işçiyi yeniden başlatmak

Kuyruk işçisi kodu ve ayarları başlarken bir kez yükler. Çalışan bir işi bozmadan yenilemek için:

```bash
php artisan queue:restart   # işçi elindeki işi bitirince kapanır
php artisan queue:work --timeout=1800
```

İşçi zorla kapatılırsa yarıda kalan içerik 10 dakika içinde "yarıda kesildi" olarak işaretlenir ve panelden "Kaldığı yerden devam et" ile sürdürülebilir. Devam eden bir üretim panelden "Üretimi durdur" ile iptal edilebilir.

## Ayarlar (`config/content.php` / `.env`)

| Değişken | Varsayılan | Açıklama |
|---|---|---|
| `ANTHROPIC_MODEL` | `claude-opus-5-5` | Metin ve görsel analiz modeli |
| `ANTHROPIC_EFFORT` | `medium` | `low` daha hızlı ve ucuz, `high` daha özenli |
| `OPENAI_IMAGE_MODEL` | `gpt-image-2` | Görsel modeli |
| `OPENAI_IMAGE_QUALITY` | `medium` | `low` / `medium` / `high` |
| `OPENAI_TTS_MODEL` | `gpt-4o-mini-tts` | Seslendirme modeli |

Yazı tipleri `resources/fonts` altındadır (Google Fonts, OFL lisanslı). Yeni bir `.ttf` ekleyip `config/content.php` içindeki `fonts` listesine yazman yeterli.

## Testler

```bash
php artisan test
```

## Proje yapısı

- `app/Services/Ai`: `ClaudeClient` (structured outputs), `ScriptWriter`, `DesignAnalyzer`, `IdeaGenerator`, `OpenAiClient`
- `app/Services/Render`: `SceneComposer` (GD tasarım katmanı), `VideoRenderer` (FFmpeg)
- `app/Services/ContentPipeline.php`: senaryo → görsel → ses → render adımları
- `app/Jobs/GenerateContentJob.php`: kuyruk işi
- `resources/js`: Vue SPA (sayfalar `pages/` altında)

> Not: Panelde kimlik doğrulama yok; yerel kullanım için tasarlandı. Sunucuya açmadan önce giriş sistemi eklenmeli.
