# PLAN

Statusi: ⬜ nije počelo · 🟨 u toku · ✅ gotovo · ⛔ blokirano (razlog)

## Faza 0 – temelj
- ✅ Specifikacija i arhitektura (`docs/`)
- ✅ Laravel 13 skelet, SQLite lokalno, git
- ⛔ GitHub repozitorij i veza s Claude projektom „finance.wingsmedia.ba“ (čeka URL repozitorija i `/send-to-project`)
- ⬜ Uloge, prava, MFA (TOTP), bez registracije, audit log
- ⬜ Demo seed sa sintetičkim podacima
- ⬜ Navigacija: Danas | Fakture | Banke | Obaveze i naplata | Plan 13 sedmica | Kontrole | Postavke

## Faza 1 – svakodnevna upotreba (Ena i Miloš)
- ⬜ Inbox dokumenata: upload (telefon/desktop), karantin, original + SHA-256, stranice, tipizacija, duplikati
- ⬜ PDF tekst (pdfparser/pdftotext) + OCR adapter (Tesseract na radniku, Null) + test na slici
- ⬜ Partneri i verzije računa dobavljača
- ⬜ Fakture, predračuni, avansi, raspodjele, statusi (ApprovalMax), četiri oka
- ⬜ Banke: računi, limiti, uvoz izvoda iz fajla; parser NLB PDF (primjeri postoje), ASA (čeka primjere)
- ⬜ Kontrole salda, duplikati izvoda, vlastiti transferi, konverzije
- ⬜ Uparivanje plaćanja i faktura, prijedlozi
- ⬜ Plan 13 sedmica, scenariji, „koliko smijem danas“, „Danas za odluku“
- ⬜ Ekran Danas i Kontrole
- ⬜ Mail ingest (Microsoft Graph) iza prekidača (čeka registraciju aplikacije u Entra ID)
- ⬜ PANTHEON: format paketa, uvoz iz fajla; API adapter (čeka URL, dokumentaciju i pristup)
- ⬜ Obavezni testovi 1–9 iz CODEX.md
- ⬜ Demo deploy na finance-claude.wingsmedia.ba (čeka pristup cPanelu)

## Faza 2 – nabavka, zalihe, naplata, porezi
## Faza 3 – profitabilnost
## Faza 4 – Brain, AI, MCP

## Pretpostavke (dok se ne potvrde)
- Obavezna rezerva: podesiva, početno 10.000 KM. Cilj dobiti 5.000 KM mjesečno je cilj, ne obaveza ni pravo na isplatu.
- Sve obaveze traže odobrenje direktora; bez auto-odobrenja.
- Mejl: Microsoft 365, posebna sandučad `izvodi@` i `fakture@` ili folder u Miloševom sandučetu.
- Demo koristi samo sintetičke podatke.
