# Communication: tamara nirnay (saral Gujarati, English akshar ma)

15 Dec 2026. Platform Services nu biju menu (Communication). Aa badha nirnay tamara chhe. **Je nirnay mein "default" par chalavyo chhe te badha pacha vali shakay tevi chhe (reversible)**; je nirnay database ma kai lakhva mange chhe te mein tamari ha vagar nathi karyo. Darek ma: **shu chhe**, **ek practical example**, **mari salah**, **tamare shu karvanu**.

Tag: **verified** = mein chalavi ne joyu. **read in source** = fakat code vanchyu. **agent-read** = agent e vanchyu, mein pachi be vaat tapasi. **unverified** = joi nathi shakyo.

Biju menu hu nathi shuru karto: **tamari ha pachi j.**

---

## Pehla "tamari ek ja vaat" (sauthi jaruri, 5 mudda)

| # | Shu | Kem jaruri |
|---|---|---|
| 1 | **D15: rights ni navi hidden menu row** - **THAYU** (mein nakki karyu ane dev + live par kari didhu) | Atyare real administrators pase Platform Services na module rows par fakat View chhe (dev par 18 mathi 2 profile, live par 14 mathi 0 ne write flags). Etle API ma "add / edit / delete" real administrator ne 403 aapse. Test organisation ma mein e flags sentinel profile ne j aapya chhe. |
| 2 | **D12: SMS gateway key rotate karo** (organisation 1 ane 6, ane live par organisation 15) | Juna code thi aa key bija organisation ne dekhati hati (COM-001). Fix thayo chhe, pan je key e dekhayi gayi hoy te badalvi joiye. Hu e rows vanchyo nathi. |
| 3 | **Live site par debug band karo** (`APP_DEBUG=false`, `APP_ENV=production`) | Live par "Debug Mode ENABLED" chhe (COM-023). Aa Communication no bug nathi, pan secrets lik thavano jokham vadharey chhe. Server tamaro. |
| 4 | **WhatsApp account INR billing par chhe ke nahi, 31 Dec 2026 pehla joi lo** | 1 Jan 2027 thi non-INR account delivery band kare (agent-read, Meta no sarkari page haju vachvo baki: W1). |
| 5 | **Je vastu fakat tame api shako:** Google Cloud OAuth client, sending mailbox, WhatsApp number + approved template, SMS DLT ids, live server par clock | Jyaa sudhi nathi, tya sudhi te bhag **"not verified"** rahese ane screen par saaf lakhelu dekhase. |

---

## D1. Stage B (baki badha jagya na email / SMS ne navi system ma lavva) - **default: aa build ma nahi**

**Shu chhe:** Aa build ma navi system ni "spine" banyi, ane juna badha send na raste "record" ane "safety floor" lagyo. Pan CRM, Reports, Talent offers vagere na darek call site ne navi system na naam-vala message type ma badalvu, juna tables band karva, be in-app inbox ne ek karva, department / team scope, reply handling ane task deadline mail e **Stage B** chhe.

**Example:** Aaje Talent offer letter juna code thi j jay chhe (record + safety floor sathe). Stage B ma e "Offer letter" message type bane, template edit thai shake, ane Activity tab ma tema thi retry thai shake.

**Mari salah:** Pehla Stage A tame screen par joi lo ane live par thodi organisation sathe chalavo. Pachi Stage B.

**Tamare shu karvanu:** "Stage B pachi" ke "Stage B ma aa fala module pehla" kaho.

---

## D2. Integrations ma je 5 tile communication na nathi (Gemini, n8n, outbound webhook, Google Calendar stub, LMS partners) - **default: kai move/delete nahi**

**Shu chhe:** Juna Integrations screen ma 9 tile hata: 4 communication na (SMTP, SMS, WhatsApp, push) ane 5 bija. Navu Communication screen fakat communication no chhe. Launcher ma "Integrations" ni jagya e "Communication" dekhay chhe. **Juno Integrations page URL thi haju khule chhe** (`/platform-services/integration`, read in source) jethi e 5 tile khoy na jaay.

**Example:** Gemini ni key kyaa setting thase? Mari salah: AI & Intelligence > Providers.

**Mari salah (darek tile):** Gemini -> AI & Intelligence > Providers. n8n ane outbound webhook -> Workflows. Google Calendar stub -> Calendar settings ma ke kadhi nakhvo. LMS partners -> LMS Administration.

**Tamare shu karvanu:** Darek tile mate ek shabd (ha / na / ahi j rakho). Tya sudhi mein kai move ke delete nathi karyu.

---

## D3. Department / team / role level na account ane niyamo - **default: v1 ma nahi**

**Shu chhe:** Account sankhya: organisation, module ane manas. Department / team no level nathi, kemke aajna koi row ke caller ne tenu jarur nathi.

**Example:** "HR department no alag mailbox" hu atyare "HR module no mailbox" tarike aapu chhu.

**Mari salah:** Jyare koi real row ke use-case aave tyare. Resolver ni chain configuration chhe, etle pachi umervu data chhe, code nahi.

**Tamare shu karvanu:** Jo koi real department mailbox chhe to kaho.

---

## D4. Mode: `observe` / `sandbox` / `live` - **default: observe (production par), sandbox (bija badha host par)**

**Shu chhe:** Darek organisation no ek mode:
- **observe:** navi system thi jata external message **record thay chhe, jatu nathi** ("Captured, not sent"). Juna raste che badhu jem chale chhe tem j chale (kai badalyu nathi). In-app notice hamesha pohonche.
- **sandbox:** fakat tamara be test recipient ne jay.
- **live:** khara message khara lokone. **Ene hu kyarey nathi chalu karto: tame j chalu karsho.**

**Example:** "ABC School" observe par chhe. HR "Welcome" mail kare to Activity ma "Captured, not sent: aa organisation haju observe ma chhe" dekhase, kai jase nahi. Tame Rules tab ma "live" kari do pachi j jase.

**Mari salah:** Pehla 1-2 organisation sandbox ma, pachi live.

**Tamare shu karvanu:** Kai organisation kyaare live karvi te tame nakki karo.

---

## D5. Clock pehli vakhat chale to junu kai na mokle - **default: 7 divas cutoff + per-run cap**

**Shu chhe:** Live par haju kai clock chalto nathi (inferred: 7 Dec audit + Workflows session). Jyare clock chalu thase, **koi junu "waiting" message nahi mokle** (7 divas karta juna ne "not sent: expired" mark kare), ane ek run ma fakat limited sankhya j.

**Example:** 12 divas pehla banelu reminder, clock chalu thay tyare jase nahi.

**Mari salah:** Aa j default rakhvo.

**Tamare shu karvanu:** Live par `schedule:run` chalu karnar manas ke tamaro `crontab -l` (D19).

---

## D6. Personal (manas na potana) Gmail account - **default: admin fakat state ane count juve, body nahi**

**Shu chhe:** Personal account (Google sign-in) ma "send-only" scope j lagshe: te mailbox vanchi nathi shakto. Admin ne fakat "connected / needs reconnect" ane count dekhay, **kya message ni body nahi** (body save pan nathi thati: `PersonalBody::forget`).

**Example:** Priya potano Gmail jode che. Admin ne dekhay "Priya: connected, aaje 3 message". Priya e shu lakhyu e koi na joi shake.

**Mari salah:** Aa j rakho. Reading scope Google ma "Restricted" chhe ane varshik security assessment mange (W: Google).

**Tamare shu karvanu:** Google Cloud OAuth client banavi aapo (D16). Tya sudhi aa bhag screen par chhupo chhe.

---

## D7. Gujarati ni lipi - **default: English akshar ma (Roles and Permissions jevi)**

**Tamare shu karvanu:** Jo Gujarati lipi joiye to kaho; e switchable chhe.

---

## D8. CRM ni 3 Next send routes (bulk-message, send-sms, send-whatsapp) - **default: server switch na chalu karo tya sudhi refuse**

**Shu chhe:** `/api/crm/bulk-message` ane be proxy koi gate, consent, cap vagar khara mail / SMS / WhatsApp mokalta hata (COM-002). Hve `COMM_NEXT_SEND_ENABLED=true` na hoy tya sudhi refuse kare chhe (g2gv0 `05cf264b`, verified: 35 test).

**Example:** CRM bulk dialog ma "Send" dabavo to hve "Sending is switched off on this server" jevu aave, kai jatu nathi. Ae tamara "sending hamesha band" niyam sathe mel khay chhe.

**Mari salah:** Switch band rakho jyaa sudhi CRM dialogs navi API par na jay (Stage B).

**Tamare shu karvanu:** "Haa, CRM bulk send atyare band" ke "Switch chalu karo, pan koi organisation mate".

---

## D9. Signup-OTP ane login-OTP

**Shu chhe:** Signup-OTP (public mail relay, koi pan address par) **band kari didhu (410), kyarey pacho nahi chalu karu**. Login-OTP: rate limit lagyo (5 request per number per 10 minute; per-address 30). Login-OTP plain text ma save thay chhe ane 3 code file ma secret hard-coded chhe: **fakat report karyu chhe, code fix Stage B** (COM-011).

**Example:** Koi public URL par 1000 vakhat OTP mokle to hve 5 pachi refused.

**Mari salah:** Aa j.

**Tamare shu karvanu:** Hard-coded secret badli nakho (D12 jevu).

---

## D10. "Decentralise" no matlab - **default: Platform Services ni consoles nu module-wise copy**

**Shu chhe:** Mein "Decentralise > Communication" ne "darek module (HR, LMS, Capability, Performance, Recruitment...) ni potani Communication panel (`?module=`)" tarike samajyu.

**Tamare shu karvanu:** Jo tamaro matlab kai bijo hoy to kaho.

---

## D11. Rights top-up (juno nirnay) - **D15 ma bhali gayo**

Mein pehla kahyu hatu "write flags missing hoy to ja top-up". Measure karyu to missing j chhe (D15 ma aankda), etle e nirnay D15 ma sampurna chhe.

---

## D12. SMS gateway key rotate - **tamaro action**

**Shu chhe:** Juna `DeliveryController::index` e jyare tamari organisation ma gateway na hoy tyare bija organisation (1 ane 6) no SMS gateway URL ane `apikey=` ape didho (COM-001, verified). **Fix thayo** (test sathe: tenant isolation test, mutation thi sidhdh). Pan je key e dekhayi hati te badalvi joiye. **Mein e rows vanchya nathi.**

**Tamare shu karvanu:** Gateway provider par key rotate karo ane pachi Communication > Accounts ma navi key nakho.

---

## D13. Safety floor "host" thi, `APP_ENV` thi nahi - **verified**

**Shu chhe:** Live par `php artisan about` e "Environment local" kahyu hatu (9 Dec runbook), etle `APP_ENV` par bharoso na rakhay. Floor **web request ni host** jue chhe: loopback / private / `.local` / `.test` hoy to **enforce** (fakat tamara be test recipient), nahi to **shadow** (nothing refuse, fakat "aa hold thayu hot" lakhe). Command-line run ma host nathi, etle shadow.

**Example:** Tamara PC par (127.0.0.1) koi pan organisation mail moklvani koshish kare to refuse; production host par juna kaam jem chale chhe.

**Mari salah:** Aa j.

---

## D14. Parent organisation nu default mailbox - **default: band**

**Shu chhe:** Dev par 24 organisation mathi 3, live par 25 mathi 8 ne parent chhe. Ek switch: "Mari group ni mailbox vapro jyare aa organisation ni na hoy". **Default band**. Jyare vaparaay tyare "why this account" ma saaf lakhelu dekhay.

**Tamare shu karvanu:** Kai group mate chalu karvu te kaho.

---

## D15. Rights ni navi hidden menu row - **tame "decide by yourself" kahyu: mein nakki karyu ane KARI DIDHU (15 Dec, dev + live)**

**Update:** raasta 1 (navi hidden row `/platform-services/communication`) dev par (22 administrator role) ane live db3 par (25) thai gayo. Undo dev par test karyo (kadhine fari umeryu). Gate: `platformright:/platform-services/workflow?module={module}|/platform-services/communication,<verb>`. Test: 53 API test pass; mutation (gate mathi navi row kadhi) te test red thay chhe. Live par code deploy na thay tya sudhi asar nathi. Evidence: `_evidence/db/rights-row-*`, changelog row 119. Neeche nu junu lakhan (shu hatu, kem) rakhyu chhe.


**Shu chhe:** API darek action par Platform Services nu "workflow" row (module-wise 7 row) check kare chhe: view = vanchvu, add = banavvu / mokalvu, edit = badalvu / test / retry, delete = kadhvu. Mein measure karyu: real administrators pase e row par write flags **dev par 18 mathi 2 profile, live par 14 mathi 0**. Etle real administrator "view" kari shake pan "edit / send" par 403.

**Be raasta:**
1. **(Mari salah) Ek navi hidden menu row** `/platform-services/communication`, administrators ne 4 flag. Precedent: Workflows ni `/platform-services/my-workflows`. Gate: `platformright:/platform-services/workflow?module={module}|/platform-services/communication,<verb>`.
2. Saat module row par administrators ne write flags nu top-up (Workflows session ne pan e j jaruri chhe: ek j guarded command banavvo, be vakhat nahi).

**Example:** HR admin "Rules" tab ma quiet hours badlava jay: atyare 403. Navi row pachi save thay.

**Mari salah:** Raasta 1, dev par pehla, before-image ane undo sathe, pachi db3 par (DB-RULES).

**Tamare shu karvanu:** "Haa raasta 1" ke "raasta 2" kaho. Hu pachi j menu / rights table chhu chhu.

---

## D16. Google sign-in (personal Gmail) - **tamare Google Cloud OAuth client aapvo**

**Shu chhe:** Driver banavyo, 7 contract test pass, **chhupo rakhyo** chhe. Chalavva mate: Web OAuth client, `gmail.send` scope fakat, tamaro Gmail test user tarike. App "Testing" ma hoy to token 7 divas ma mari jay (agent-read: Google forum, primary page haju vachvo baki).

**Tamare shu karvanu:** Client id / secret `.env` ma (hu git ma nathi nakhto). Tya sudhi "not verified".

---

## D17. WhatsApp: number, approved template, INR billing

**Shu chhe:** WhatsApp fakat **approved template** mokle. Hamna **koi message type SMS ke WhatsApp channel nathi aapto** (known defect): jyaa sudhi tame gateway ane approved template na aapo, te channels kono par configure nathi thati.

**Tamare shu karvanu:** WhatsApp Cloud API number + utility template (ke Meta no test number ma tamaro test phone recipient tarike), account ni billing currency INR chhe te joi lo (31 Dec 2026).

---

## D18. SMS: DLT ids

**Shu chhe:** India ma SMS mate DLT entity, header, template id jaruri. Aaje fakat tenant 244-265 mate ek hard-coded template id chhe (agent-read). Navi system ma template sathe DLT ids rakhvani jagya chhe; vagar ni SMS **plain sentence sathe refuse** thase.

**Tamare shu karvanu:** DLT entity / header / template ids.

---

## D19. Delivery clock live par

**Shu chhe:** Live par scheduled kaam chalavva koi clock nathi (inferred; Workflows session ni measurement). Navo `communications:dispatch` command potano heartbeat rakhe chhe: Communication ni upar ni strip kahe "Delivery clock running, last tick 12 s ago" ke "Delivery clock has never run on this server...". **Dev par aaje strip e e j "never run" lakhyu (verified).**

**Tamare shu karvanu:** Live server par `schedule:run` chalu karnar, ke tamaro `crontab -l` paste karo.

---

## D20. Juna screens nu bhavishya

| Juno screen | Aaje | Mari salah |
|---|---|---|
| Integrations (`/platform-services/integration`) | Launcher mathi gayo, URL thi khule | D2 pachi redirect |
| Juno Communication console (3 nakli contact, browser storage log) | **Kadhi didho** (3 mock file delete, g2gv0 `feb112db`) | - |
| Settings > Delivery | Haju chale chhe (e j ek vastu jyaa real mailbox config thay chhe) | Navi Accounts tab ma data jay pachi link banavvi (no twin screens) |
| My Profile > Notifications | Channel x category grid umeryu | - |

**Pan dhyan:** Juna Integrations, Communication ane Settings > Delivery par **Test ke Send hu nathi dabavto** (tamaro niyam).

---

## D21. Live (db3) par shu thayu

**Shu chhe:** **Be navi migration (6 khali table: `g2g_comm_*`) live par apply thai chhe**, DB-RULES na badha safeguard sathe: dry run, `zz_probe_` scratch probe (12 mathi 12 pass, MariaDB 10.1.48 par), before-image, undo, SELECT check, `DB-CHANGELOG` row 117. **Live par kai data row nathi lakhyo. Kai menu / rights row nathi badli. Koi organisation observe thi aagal nathi.** Live structure dev jevi j (verified).

**Undo:** darek table drop karvi (khali chhe, kai kharab thatu nathi).

---

## D22. Module na potana screen ma Communication panel ane "message mokalo" dialog - **mein nakki karyu: atyare nahi jodu (15 Dec)**

**Update:** tame "decide by yourself" kahyu. Nirnay: atyare koi module screen ma nathi jodtu (bija session na chalta kaam sathe takraav ane "duplicate screen nahi" salah). `?module=` view thi darek module nu potanu Communication male chhe. Jyare tame kaho "aa screen ma button joiye", tyare ek j jagya e jodu. Neeche junu lakhan.


**Shu chhe:** Mein **be ghatak banavya chhe**: (1) `CommunicationPanel` (ek module na Messages + Activity, bija module na screen ma ghusadva), (2) `SendMessageDialog` (mokalta pehla "kayo account ane kem" batave). **Pan koi module screen ma jodya nathi** (g2gv0 ma tapasyu: koi import nathi, read in source). Aaje "darek module nu potanu view" fakat `/platform-services/communication?module=hrms` (existing Platform Services pattern) thi male chhe.

**Kem na jodyu:** HR / LMS / Capability / Performance / Recruitment na screens bija session (Roles and Permissions) ane tamara dwara chalta kaam ma chhe; tamari "no duplicate screens" salah mujab kai jagya e ghusadvu e tamaro nirnay.

**Example:** HR Employee Directory ma employee par "Send message" button: dialog khule, "E-mail via School mail (HR)" batave, Send. Atyare e button nathi.

**Mari salah:** Pehla Employee Directory (HR employee message), pachi Performance (review reminder), Recruitment (candidate mail). Darek ma ek button + panel.

**Tamare shu karvanu:** Kai screen ma kya jodvu te kaho.

---

## Je mein vagar puchhe nathi karyu (yaad)

- Push nathi karyu, deploy nathi karyu, koi navi branch nathi banavi.
- Koi message real recipient ne nathi mokalyo. Testing ma fakat tamara be test recipient (`.env` ma, git ma nahi) ke sentinel (`.invalid`) address.
- Juna 3 screens (Integrations, Communication, Settings > Delivery) par Test / Send nathi dabavyu.
