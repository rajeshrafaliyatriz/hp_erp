# Audit Log: user guide (saral Gujarati, English akshar ma), 15 Dec 2026 sanje

**Dhyan:** je pagla mein **browser ma jate chalavya** te "(joyu)" chhe. Je fakt **API/test thi** karya te "(API thi)" chhe. **Live URL haji nathi**, kem ke deploy nathi thayu: deploy pachi aa j raste chalshe (live front end `g2gv0.vercel.app`, backend `hp.triz.co.in`: **unverified**, deploy pachi tapasvu).

**Dev par URL:** `http://localhost:3000/platform-services/audit-log` (**localhost** vapro, 127.0.0.1 nahi).

## Koi jovi shake?

| Tame | Shu dekhay |
|---|---|
| **Administrator, Auditor** | "Audit log" ane "My activity" tab, Export, Technical details |
| Bija koi je ne Roles and Permissions ma **Audit** no right aapyo | "Audit log" (potani nodh + HR hoy to business nodh), "My activity" (jo ene biju kai screen na hoy to sidebar khali hoy ane shell "no screens yet" kahe: Audit Log nu page launcher thi j khule; AU-023) |
| **Sadharan employee** | faqt **"My activity"** (je potane kidhu ane je potani vishe thayu) |

## Pagla

1. Login karo (Administrator athva Auditor). **Platform Services** kholo, **Audit log** par click. (joyu)
2. Upar patti: **"Recording normally"**, chhelo event kyare, 24 kalak ma ketla, ketla "haji seal nathi thaya". (joyu)
3. Niche tabel: **Time, Who, What happened, Module, Outcome.** Vakyo shabdo ma, koi ID nahi. (joyu)
4. **Row par click** (ya Tab thi row par jai Enter): jamni baju drawer: kone kidhu, konni vishe, kyare (IST), module, **"What changed"** (pehla / pachhi), **"Technical details"** (fakt administrator/auditor). Band mate **Esc** ya Close; focus pacho row par aave. (joyu)
   - "Details of what changed were not recorded for this kind of event" lakhyu hoy: te floor ni line chhe, value nathi. (joyu)
   - Juni nodh par "Old log" nishan ane "Old log entry" note: juni nodh ma pehla-pachhi hota j nahi. (joyu)
   - Nam ni baju "(current name)": te nam atyare shodhelu chhe, juni nodh ma sachvayelu nathi. (joyu)
5. **Filters:** Module, From/To, Action, Person, "Done by" (A person / Automatically), Outcome, Search (nam, udaharan "Esha"), **Reset**. (joyu)
6. **My activity** tab: potani nodh. Employee fakt aa j joshe. (joyu)
7. **Export:** upar jamni baju (administrator/auditor): CSV utre; **export pote pan Audit Log ma nodhay chhe.** (joyu)
8. Phone (390 px): "Filters" button ma filters chhupaay. (joyu)
9. **Employee ni history:** Employee Directory ma employee kholo, **History** tab. (joyu)
10. **Role ni history:** Roles and Permissions ma role pasand karo, **Edit role** ni baju **History** (fakt administrator/auditor). (joyu; "bija ne button na dekhay" te API thi nihalyu)

## Nodh ubhi karvi (test mate; test organisation ma, asli ma nahi)

| Kriya | Aapni nodh | Status |
|---|---|---|
| Role no **data scope** badalvo | "X changed what the role ... can see, from ... to ..." | real stack, verified |
| **Employee** profile badalvo | "X updated the profile of Y" + pehla/pachhi; mobile adhuru chhupayelu | real stack, verified |
| **Khotu password** sathe login | "A sign-in to the account of Y failed" | real stack, verified |
| **Leave type** banavvo/badalvo/band/delete | "X created the leave type ..." vagere | real stack, verified |
| Koi pan bijo fer-far (udaharan holiday) | "X made a change in Leave: Create holiday" (value vagar) | real stack, verified |
| Safal login | "X signed in" | code ma chhe; **unverified** (test user no password nahoto) |

## Je haji nathi thatu

Floor Blade pages (session login), anonymous forms ane artisan/queue/scheduler na fer-far ne nathi pakadto; ghani modules ma pehla-pachhi value nathi (fakt "made a change"). History tab fakt employee ane Roles ma. Juni nodh ma pehla-pachhi hoy j nahi (khoti value banavi nathi).
