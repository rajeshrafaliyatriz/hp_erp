# Communication: saral samaj (Gujarati, English akshar ma): "badhu ek j jagya e, saral rite"

15 Dec 2026. Tame kahyu: "mane confusion chhe, tame j nakki karo ane vistar ma samjavo." Aa file e kaam kare chhe. **Je nirnay tamara hata te hve mein nakki kari didha chhe** (section 3). Tamare fakat **thodi vastu** karvi chhe (section 4), ane **e na karo to pan kai tuttu nathi** (section 5).

Tag: **verified** = mein chalavi ne joyu. **read in source** = fakat code vanchyu. **unverified** = joi nathi shakyo.

---

## 1. Aa system shu chhe? (post office no udaharan)

**Pehla:** school / company ma email, SMS, WhatsApp mokalva na **ghana alag raste** hata. Darek module (HR, CRM, Reports...) potano potano code ane potano password rakhe. Koi ek jagya e joi na shake ke "aaje kone shu gayu?". Ane "Delivered" lakhyu hoy pan kharekhar fakat "server e lai lidhu" hatu.

**Hve:** **ek j post office**. Darek module bas kahe: "aa manas ne aa patra moklo". Post office nakki kare: kai peti (mailbox) thi moklvu, manas e "mane na moklo" kahyu chhe ke nahi, ane **darek patra no hisaab (rasid)** ek j copy ma lakhe.

Screen par 4 tab (`/platform-services/communication`):

| Tab | Post office ma shu | Ek line ma |
|---|---|---|
| **Accounts** | Kai peti (mailbox / SMS gateway / WhatsApp number) thi patra jay | Peti umero, test karo ("connection chale chhe?"), badlo |
| **Messages** | Patra ma shu lakhelu | Darek prakar na message nu wording (example "Welcome"), preview |
| **Activity** | Rasid book | Kone shu mokalyu, shu thayu (gayu / roki didhu / khabar nathi) |
| **Rules** | Post office na niyamo | Kyare mokle, divas ma ketla, shaant samay, kone j mokle |

**Safety floor (surakshaa no dibbo):** tamari PC par (dev) **khara patra koine nathi jata, fakat tamara be test pata ne**. Baki badhu "roki didhu, kaaran lakhyu" tarike rasid ma lakhay. Aa niyam **host** thi nakki thay chhe (tamari PC = local), production server par juna kaam jem chale chhe tem j chalse.

**Mode (darek organisation no):**
- **Watching only** (shuruaat): navi screen thi banela message **record thay chhe, jatu nathi**.
- **Test only:** fakat test recipient ne.
- **Live:** khara lokone. **Aa fakat tame chalu karsho.**

**"Delivered" kyarey juthu nahi:** email / SMS "Handed to the mail server / SMS gateway" (server e lidhu). Fakat WhatsApp (Meta kahe tyare) ane in-app "Delivered / Read" kahi shake.

---

## 2. Aaje shu chalu chhe ane shu nathi (imandari thi)

| Vastu | Sthiti | Kem |
|---|---|---|
| Ledger, safety floor, resolver, 4 tab screens, My Profile channel grid | **Chalu, test thayu** | 366 test ek j run ma pass (pachi rights badlav pachi API na 53 test fari pass); asli browser ma 23 page joya, Communication na darek page par accessibility check 0 problem |
| Delivery clock (waiting message mokalva no) | **Banyo chhe, live par chalto nathi** | Live server par scheduler chalu karvu pade (section 4, vastu 4) |
| Rights (permission) | **Hve thik chhe** (D15, section 3) | Real administrators ne hve Communication ma add / edit / delete male |
| Khara email / SMS / WhatsApp mokalvu | **Test nathi thayu** | Tamari taraf thi mailbox, WhatsApp number + approved template, SMS DLT ids joiye |
| Personal Gmail (Google sign-in) | **Banyu chhe, chhupu chhe** | Google Cloud OAuth client joiye |
| Module na potana screen ma "Communication" panel / "message mokalo" button | **Banya chhe, koi screen ma jodya nathi** | Section 3, D22 |
| Push notification | **Nathi** | FCM file nathi |
| Code deploy | **Thayu: PR #649 + #449 merge, live par `schedule:run` chalyo (15 Dec)** | Fakat cron (har minute) tame confirm karo |

---

## 3. Je nirnay mein tamari vatte nakki karya (badha pacha vali shakay)

| # | Vishay | Mein shu nakki karyu | Kem |
|---|---|---|---|
| **D15** | **Permission (rights)** | **Navi hidden row** banavi: `/platform-services/communication`. **Dev par 22 ane live (db3) par 25 administrator role ne** 4 right (view / add / edit / delete) aapya. **Thai gayu.** | Real administrators ne pehla fakat "joi shakvu" malatu hatu; write right 7 module row par dev par 18 mathi 2, live par 14 mathi 0 ne hata. Workflows session e e j rite `my-workflows` row banavi hati, etle same prakar. Fakat navi row ane navo hidden grant, kai juno badlyu nathi. **Undo test karyo** (kadhine fari umeryu). Live par code deploy na thay tya sudhi asar nathi (row hidden chhe) |
| **D22** | Module screen ma panel / button | **Atyare nahi jodu.** `?module=hrms` vala view thi darek module nu potanu view male chhe. | HR Employee Directory vagere screens bija session (Roles and Permissions) ane tamara chalta kaam ma chhe; tamari "duplicate screen nahi" salah mujab hu tya ghusadi ne takraav na karu. Jyare tame kaho "Employee Directory ma button joiye", tyare ek j jagya e jodu |
| **D2** | Integrations na 5 non-communication tile (Gemini, n8n, webhook, Calendar, LMS partners) | **Kai move / delete nahi.** Juno Integrations page URL thi khule chhe ane "Other connections (5)" ma dekhay chhe | Delete / move aapni ha vagar nahi (tamaro niyam). Bhavishya ni salah: Gemini AI > Providers; n8n + webhook Workflows; Calendar stub kadhi nakhvo; LMS partners LMS Administration |
| D1 | Baki badha juna senders ne navi system ma lavva | **Aa build ma nahi** (Stage B) | Pehla aa screens tame vapro, pachi |
| D3 | Department / team scope | **Nahi** | Koi real jarur nathi |
| D4 | Mode | **Watching only** (shuruaat), tame live karo | Surakshit |
| D5 | Clock pehli vakhat chale | **7 divas thi juna kai nahi mokle** | Achanak junu badhu nahi nikle |
| D6 | Personal Gmail | Admin fakat state juve, body nahi | Privacy |
| D7 | Gujarati lipi | **English akshar** (jem aa) | Jem Roles and Permissions ma hatu. **Jo Gujarati lipi joiye to kaho** |
| D8 | CRM bulk send (juna 3 route) | **Band rakhvu** (`COMM_NEXT_SEND_ENABLED` chalu na kar tya sudhi) | Pehla gate vagar khara message jata hata |
| D9 | Signup-OTP | **Band (410), kyarey chalu nahi** | Koi pan ne email mokli shakto |
| D13 | Safety floor | **Host thi** nakki, `APP_ENV` thi nahi | Live par `APP_ENV` "local" dekhato hato |
| D14 | Parent organisation no mailbox | **Band** (switch tame chalu karo) | Anajane bija nu mailbox na vaparay |

---

## 4. Tamare j karvanu (fakat 4 vastu; priority mujab)

### Vastu 1: SMS gateway ni key badli nakho (10 minute) | **Aa surakshaa mate sauthi pehli**
- **Kem:** juna code thi koi organisation na admin ne **bija organisation (1 ane 6) ni SMS gateway ni key** dekhati hati. Hve bhool sudhari didhi (test thi sidhdh), pan je key dekhayi gayi hoy te "juni gaNay". Hu e rows vanchyo nathi.
- **Kem karvu:** tamara SMS provider ni website / dashboard ma jao > API key / password "Regenerate" karo > pachi navi key Communication > Accounts > SMS ma nakho.
- **Na karo to:** jooni key koi e joi hoy to te vapri shake.

### Vastu 2: Live site par "debug" band karo (5 minute, server sambhalnar sathe)
- **Kem:** 9 Dec na server output ma live par "Debug Mode ENABLED" ane "Environment local" hatu. Debug chalu hoy to error page par secrets dekhai shake.
- **Kem karvu:** server ni `.env` ma `APP_DEBUG=false` ane `APP_ENV=production`, pachi `php artisan config:clear`. (Server tamaro / tamari team no, hu live server nathi aadto.)
- **Na karo to:** Communication na pan secrets mate jokham vadhare.

### Vastu 3: WhatsApp ni billing INR chhe ke nahi, 31 Dec 2026 pehla joi lo (jo WhatsApp Cloud API vapro chho to)
- **Kem:** mari research mujab (agent-read, Meta nu sarkari page haju mein joyu nathi): 1 Jan 2027 thi non-INR account par delivery band thai shake.
- **Kem karvu:** Meta Business Manager > WhatsApp Manager > payment settings ma currency joi lo. Jo WhatsApp vaparta j nathi to kai karvanu nathi.

### Vastu 4: Live server par "clock" chalu karo (jyare live par waiting message mokalva hoy tyare)
- **Kem:** live par koi scheduler nathi (inferred). Etle "waiting" message jashe nahi. Screen kahe chhe: "The delivery clock has never run on this server."
- **Kem karvu:** server par ek line cron: `* * * * * cd /path/to/hp_erp && php artisan schedule:run`. Ya mane tamaro `crontab -l` paste karo, hu tapasi dau.
- **Na karo to:** kai tuttu nathi; "Watching only" ma to kai mokalatu ja nathi.

### Pachi (jyare khara message mokalva hoy tyare j): 
Ek ek channel mate tamare aa aapvu padse: **Email:** ek sending mailbox (app password sathe). **WhatsApp:** Cloud API number + approved template. **SMS:** DLT entity / header / template ids. **Personal Gmail:** Google Cloud OAuth client. **Push:** FCM file. Jyaa sudhi te na aape, te channel "not verified" rahese ane screen par saaf lakhelu dekhase. **Pachi mane kaho, hu ek ek channel tamara be test recipient ne test karis.**

---

## 5. Jo tame kai na karo to?

**Kai tuttu nathi.** Navi system "Watching only" par chhe, juna raste jem chalta hata tem j chalse (fakat CRM bulk 3 route band chhe: D8). Fakat: (1) SMS key ni jokham baki, (2) live par debug, (3) khara message nu test baki.

---

## 6. Live par chalu karva no kram (jyare tame "haa" kaho)

1. **Database:** be migration (6 khali table) ane aaje nu navu rights row **live par thai gaya chhe** (kai juno badlyu nathi).
2. **Pehla back end deploy** (hp_erp `Milan-2` merge pachi), **pachi front end** (g2gv0 `milan1`). Ulto kram nahi.
3. Pachi tame Communication > Rules ma mode **Test only** karo, test recipient ne test karo, pachi **Live**.

Push / deploy hu nathi karto (tamaro niyam). PR merge tame karsho.

---

## 7. Shabdkosh (je shabdo confusion kare chhe)

| Shabd | Saral artha |
|---|---|
| **Ledger** | Rasid book: darek message nu ek row |
| **Resolver** | "Kai peti thi, jaay ke nahi" nakki karnar. Screen par "why this account" ma te j vaat vachay chhe |
| **Template** | Message nu taiyar wording ({{nam}} jevi jagya sathe) |
| **Safety floor** | Surakshaa no dibbo: fakat tamara test pata ne jay |
| **Observe / Sandbox / Live** | Watching only / Test only / Live |
| **Clock (dispatch)** | Ghadiyal: je "waiting" message ne samay thaye mokle |
| **Migration** | Database ma navi table / row umervani script |
| **DLT** | India ma SMS mate sarkari registration (entity, header, template) |
| **OAuth client** | Google sathe "manas ni parvangi thi tena Gmail thi moklo" mate no Google Cloud no setup |
| **Rights row** | Menu ni "chaavi": je role pase hoy te screen vapari shake |

---

## 8. Haju test nathi thayu (saachu)

Khara email / SMS / WhatsApp delivery; live par clock ane resolver; asli login form (mein token vaparyo); dark mode; formal design-skill pass (Unslop / impeccable / Vercel guidelines); navu rights row asli administrator login thi browser ma (PHPUnit ane database check thi sidhdh, browser ma nahi).
