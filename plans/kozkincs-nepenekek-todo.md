# Közkincs népénekek közzététele – teendők

Felvéve: 2026-12-28. Állapot: nincs elkezdve.

## Cél

Jogi okokból alig van letölthető kottánk (4 közzétett), pedig a népénektári anyag nagy
része valószínűleg közkincs. Találjuk meg, mi tehető közzé, és ajánljuk fel az
Ingyenes kották rovatba.

## Amit már tudunk

- A letöltött nepenektar.hu listákban (`import/nepenektar/*.html`) kb. 1150 egyedi tétel
  van, kb. 630-nál szerepel a dallam forrása (`Dallam:`). Túlnyomórészt régi forrás:
  gregorián típusdallam, Cantus Catholici, Tárkányi–Zsasskovszky, Bozóky, Náray stb.
- A szűk keresztmetszet a **szöveg**: a listákban nincs szövegszerző, a tételek saját
  oldalán viszont a három megnézettből mindháromnál volt (`Szöveg:`).
- Kb. 1060 énekhez van nepenektar.hu link a `music_urls` táblában.
- Kottánk van a Hozsanna 408 énekéből 90-hez, az ÉE 1000 énekéből 214-hez (átfedéssel;
  helyi adatbázis). Több közülük csak kezdősor.
- A védelem a szerző halálát követő 70. év végéig tart. Még védett például: Harmat Artúr
  (2032 végéig), Sík Sándor (2033), Kodály Zoltán (2037), Szedő Dénes (2053).
  Az évszámokat felhasználás előtt ellenőrizni kell.
- A nepenektar.hu kottaképeit nem vesszük át: nem találtunk rajtuk licencet. Csak saját
  szedés jöhet szóba.

## Teendők

- [ ] **1. Próba a 90 kottás Hozsanna-énekkel:** a szöveg és a dallam szerzőjének, forrásának
      lekérése a nepenektar.hu-ról (lassú tempóban, csak szöveges adat), majd
      zöld/sárga/piros lista, adatbázis-módosítás nélkül.
      A link nélküli énekek sárgák, kézi utánanézéssel.
  - zöld: szöveg és dallam is régi, vagy a szerző 70 évnél régebben meghalt
  - sárga: hiányos adat, „igazított” dallam, ismeretlen fordító
  - piros: még védett szerző
- [ ] **2. Döntés** a próba alapján: megéri-e a teljes, kb. 1060 énekes körre kiterjeszteni.
- [ ] **3. Eredetadatok tárolása** az énekeknél (szövegszerző, dallamforrás): megtervezni,
      elég-e ehhez a meglévő `author_music.author_type`.
- [ ] **4. Csak kezdősoros kották kiszűrése** és kiegészítése a zöldek között.
- [ ] **5. Csoportos felajánlás** a zöld, teljes kottákra, kitöltött forrással. A jóváhagyás
      szerkesztői döntés marad.
- [ ] **6. A `/kotta-jogok` oldal pontosítása** (`resources/markdown/kotta-jogok.md`): túl
      általánosan ír az ÉE és a SzVU védettségéről; ellenőrizni kell a kritikai kiadások
      magyarországi önálló védelméről szóló állítást is.
- [ ] **7. Határesetek tisztázása** jogásszal vagy az Artisjusszal, főleg a szerkesztői
      igazítások és a szövegátdolgozások.
