# Role Synchronizer (Rol Senkronizasyon Eklentisi)

[English](README.md)

**OJS 3.3.0.x** için açık kaynak genel eklenti.

Role Synchronizer, aynı OJS kurulumundaki bir derginin kullanıcı rollerini başka bir dergiye kopyalar. Birden çok dergisi olan yayıncı, bir derginin hakemlerine, yazarlarına ve öbür kullanıcılarına başka bir dergide aynı rolleri tek adımda verir; kullanıcıları tek tek kaydetmek gerekmez.

> **Güvenlik: 1.0.0.0 sürümünü kullanmayın.** O sürümde bir erişim denetimi eksikti. Kuruluysa 1.1.0.1 ya da sonrasına güncelleyin ya da eklentiyi kapatın. Ayrıntı: [CHANGELOG.md](CHANGELOG.md).

## Özellikler

- **Yalnız site yöneticisi için.** Başka hiç kimse aracı göremez ve çağıramaz.
- **Seç, önizle, onayla.** Hiçbir şey yazılmadan önce hangi kullanıcı gruplarının eşleştiğini ve kime hangi rolün ekleneceğini görürsünüz.
- **Aynı kullanıcı grubu.** Kaynak derginin Dil Editörü burada da Dil Editörü olur. Eşi olmayan grup atlanır.
- **Yalnız ekler.** Var olan roller hiçbir zaman değiştirilmez ve silinmez. Aynı kopyalamayı yeniden çalıştırmak yeni bir şey eklemez.
- **Geçmiş ve geri alma.** Her çalıştırma kayda geçer ve geri alınabilir.
- **Güvenli varsayılanlar.** Hakem, Yazar ve Okur doğrudan sunulur; editör rolleri Gelişmiş başlığı altındadır.
- İngilizce ve Türkçe arayüz. Başka bir arayüz dilinde eklentinin metinleri İngilizce görünür.

## Kurulum

1. OJS'e site yöneticisi olarak girin.
2. **Ayarlar > Web Sitesi > Eklentiler > Yeni Bir Eklenti Yükle** yolundan `roleSynchronizer-ojs3.3-<sürüm>.tar.gz` dosyasını yükleyin. Kurulu bir kopyayı güncellemek için eklentinin satırındaki **Yükselt** seçeneğini kullanın.
3. Eklentiyi rolleri alacak dergide etkinleştirin.

Kaynak koddan kurmak için klasörü `plugins/generic/` altına `roleSynchronizer` adıyla koyun ve eklentiyi etkinleştirin. Eklenti iki tablosunu araç ilk açıldığında kurar.

**1.0.0.0'dan güncelleme:** **Yükselt** seçeneğini kullanın (OJS önce eski klasörü siler). Dosyaları elle kopyalıyorsanız önce eski `roleSynchronizer` klasörünü silin; yeni dosyaları üzerine kopyalamayın.

## Kullanım

1. Site yöneticisi olarak rolleri **alacak** dergiyi açın.
2. **Ayarlar > Web Sitesi > Eklentiler** sayfasında Rol Senkronizasyon eklentisinin **Ayarlar** penceresini açın.
3. Kaynak dergiyi ve rolleri seçin, **Önizle** düğmesine basın.
4. Önizlemeyi inceleyin:
   - tablo, kaynak derginin her kullanıcı grubunu ve bu dergide gideceği grubu gösterir; bir grubu dışarıda bırakmak için işaretini kaldırın;
   - liste, rol eklenecek kişileri gösterir.
5. Onay kutusunu işaretleyin ve **Rolleri ekle** düğmesine basın.

### Gelişmiş

| Seçenek | Varsayılan | Ne yapar |
|---|---|---|
| Editör rolleri (Bölüm Editörü, yardımcı roller, Abonelik Yöneticisi, Dergi Yöneticisi) | seçili değil | Bu roller gönderilere ve ayarlara erişim verir. Dergi Yöneticisi rolü ikinci bir onay ister. |
| Eşleşen grup yoksa rolün ilk grubuna ekle | kapalı | Kapalıyken bu dergide eşi olmayan kullanıcı grubu atlanır. |
| Devre dışı hesapları da kopyala | kapalı | Kapalıyken devre dışı hesaplar dışarıda kalır. |

### Geçmiş ve geri alma

**Geçmiş** sekmesi derginin her çalıştırmasını listeler: tarih, çalıştıran, kaynak dergi, roller, eklenen atama sayısı ve durum.

- **Geri al**, o çalıştırmanın eklediği rol atamalarını kaldırır. Arada o rolle bir gönderiye atanmış kullanıcının ve dergide değerlendirme ataması olan hakemin rolü kalır; çalıştırma o zaman "kısmen geri alındı" görünür.
- **Sürdür**, yarıda kalan bir çalıştırmayı (örneğin tarayıcı kapandığı için) tamamlar. Çalıştırma durduktan 15 dakika sonra, çalıştırmanın başlamasından sonraki 24 saat boyunca sunulur; daha sonra çalıştırma yalnız geri alınabilir.
- Geri alma, bir rolü kaldırmadan önce iki şeye bakar: o kullanıcı grubuyla bir gönderiye atama ve hakemler için dergide değerlendirme ataması. Rolün başka kullanımlarına bakmaz (örneğin bir bölüme atanmış bölüm editörü); editör rollerinin kopyasını geri almadan önce bunları siz denetleyin.

## Önemli notlar

- Kullanıcılara **bildirim gönderilmez**; kaynak derginin Dergi Yöneticileri de kullanıcı listesinin kopyalandığını görmez (geçmiş yalnız rolleri alan dergide tutulur). Yalnız iki dergide de çalışmayı bekleyen kişilerin rollerini kopyalayın ve kaynak dergiye haber verin.
- Kapatılmış (yayında olmayan) bir dergi kaynak olabilir; böylece dergi kapatılmadan önce kullanıcıları taşınabilir.
- Site yöneticisi rolü hiçbir zaman kopyalanmaz.
- Kaynak dergide aynı rolün iki grubunda olan kullanıcı (örneğin Dil Editörü ve Mizanpaj Editörü), bu dergide iki grup da varsa ikisine de eklenir.
- Geri alma, çalıştırmanın eklediği atamayı, sonradan elle kaldırılıp yeniden verilmiş aynı atamadan ayırt edemez; kaldırır.
- Eklenti kapatılınca geçmiş silinmez.

## Teknik bilgiler

- **OJS sürümü:** 3.3.0.x (PHP 7.4 – 8.2)
- **Veritabanı:** kendi iki tablosu, `role_synchronizer_runs` ve `role_synchronizer_items`. Rol atamaları `user_user_groups` tablosuna OJS üzerinden yazılır.
- **Diller:** İngilizce, Türkçe

## Sorun giderme

**Ayarlar bağlantısı yok.** Site yöneticisi olarak girmediniz ya da eklenti bu dergide etkin değil.

**Ayarlar penceresi yetki mesajı gösteriyor.** OJS 3.3 bir derginin eklenti ayarlarını yalnız o derginin Dergi Yöneticilerine açar. Dergide rolü olmayan site yöneticisi önce o dergiye Dergi Yöneticisi olarak kaydolmalıdır (dergiyi oluşturan yönetici için OJS bunu kendiliğinden yapar).

**"İstek doğrulanamadı."** Oturumunuzun süresi dolmuş. Sayfayı yenileyip yeniden deneyin.

**"Bu dergide başka bir çalıştırma sürüyor."** Bitmesini bekleyin. Yarıda kalan çalıştırma 15 dakika sonra Geçmiş sekmesinden sürdürülebilir ya da geri alınabilir.

**"Önizlemeden bu yana kullanıcılar ya da kullanıcı grupları değişti."** Arada biri kullanıcıları ya da grupları değiştirdi. Yeniden önizleyin.

**"İşlem tamamlanamadı."** Sunucunun PHP hata günlüğüne bakın; bu eklentinin satırları `roleSynchronizer:` ile başlar.

## Destek

OJS Services · [info@ojs-services.com](mailto:info@ojs-services.com) · [ojs-services.com](https://ojs-services.com)

## Lisans

GNU Genel Kamu Lisansı v3. Bkz. [LICENSE](LICENSE).
