# Communication: user guide (saral Gujarati, English akshar ma)

15 Dec 2026. Aa guide **asli screen joine** lakhyo chhe (dev par, test organisation ma). Darek step ma: **kya jaavu**, **shu dabavu**, **example value**, **shu dekhavu joiye**. Jo kai alag dekhay to te problem chhe: mane kaho.

**Mukhya niyam (pehla vanchjo):**
1. **Atyare tamari PC / dev par khara message koine nathi jata** (fakat tamara be test recipient ne). Screen upar e j lakhelu dekhase.
2. **"Handed to the mail server" no matlab "Delivered" nathi.** Email server kahe chhe "me lai lidho"; inbox ma pohonchyo ke nahi e e kahetu nathi. Fakat WhatsApp ane in-app "Delivered / Read" kahi shake.
3. **Juna screens (Integrations, Settings > Delivery) par "Test" ke "Send" na dabavo**: e koi pan typed address par khara message mokle chhe.

---

## 0. Kon, kya, ane right

| Kon | Kya | Right |
|---|---|---|
| **Administrator** | `/platform-services/communication` (Platform services > Communication) | Platform Services na module row par View (vanchva), Add (banavva / mokalva), Edit (badalva / test / retry), Delete (kadhva). **Atyare real administrators ne Add / Edit / Delete nathi: D15 pachi.** |
| **Employee** | `/settings?s=notifications` (My Profile > Notifications) | Koi special right nahi |

Communication page par employee jay to "You don't have access to this screen" dekhay.

---

## 1. Upar ni strip (darek tab par dekhay)

Tran vaakya (aa asli screen par):
1. **"The delivery clock has never run on this server. Messages that have to wait will not be sent until it does."** Matlab: je message "waiting" ma chhe te jashe nahi jyaa sudhi server par `communications:dispatch` na chale. Jyare chale tyare "Delivery clock running, last tick ..." dekhase.
2. **"Only the test recipients can receive anything from this server. Every other message is held back, and the reason is recorded."** Matlab: safety floor chalu chhe.
3. **"Messages sent from the new screens are recorded but not sent. Messages from the older screens go out as they always have."** Matlab: organisation "Watching only" mode ma chhe (section 5).

---

## 2. Accounts tab: kya thi message jay chhe

**URL:** `/platform-services/communication?tab=accounts`

Tran vibhag: **E-mail**, **SMS**, **WhatsApp**, ane niche **"Other connections (5)"** (Gemini, n8n, outbound webhook, Google Calendar, LMS partners: e communication na nathi, fakat dekhava mate).

**Account card (example "School mail"):** nam, address (`office@...`), chip "Ready", "Last success", "Sent in the last 7 days", "Used by". Button: **Test**, **Edit**, **Remove**.

### 2.1 Email account umervo (Add account)
1. **Add account** (upar jamne) dabavo, "E-mail" pasand karo.
2. **Name:** "School mail". **Mail provider:** Gmail ke Microsoft 365 ke Other (pasand karo to server ane port potano bhari jay). **From address:** tamaro mailbox, e j login nu nam chhe. **Display name:** "ABC School". **Mail server:** `smtp.gmail.com`. **Port:** `587`. **Password:** Gmail ma "app password" (normal password nahi).
3. **Save**.
4. **Dekhavu joiye:** nava card ma chip "Ready" ke "Needs attention". Password pachi kyarey dekhato nathi ("stored encrypted and never shown again").

### 2.2 Test (connection check)
- **Test** dabavo. Jo "to" khali rakho to **kai mokalatu nathi**, fakat server ni sathe connection tapase chhe. **Dekhavu joiye:** "The connection works" ke saaf kaaran.
- Jo address lakho to e **fakat tamara test recipient** (ke jo floor enforce na hoy to tamaro potano address) hoy shake; bija address ne "Nothing was tested" kahe chhe.

### 2.3 Edit / Remove
- **Edit:** drawer "Change School mail" khule chhe. **Password: "Saved" + "Replace"**: password badalvo hoy to j Replace dabavo. **Module** pachi badlay nahi (badalva remove + add).
- **Remove:** account kadhe chhe (confirm puchhe).

### 2.4 SMS / WhatsApp
- **Add SMS** / **Add WhatsApp**. SMS: gateway URL, parameters; WhatsApp: number, phone number id, access token. **Hamna koi message type SMS / WhatsApp par nathi: gateway + approved template aavya pachi.**

---

## 3. Messages tab: message nu wording

**URL:** `/platform-services/communication?tab=messages`

1. **Left ma list**, module mujab (Capability, HRMS, Learning, Organisation, Sales & Marketing, Talent, Task management). Upar **Search messages**.
2. Koi message pasand karo (example **"A task you did was sent back"**).
3. **Jamna bhag ma:** tab "In the app" / "E-mail". Chip **"Platform default"** (tamari organisation e haju badalyu nathi).
4. **Subject** ane **Message** edit karo. **"Variables you can use"** na chip (example *Task title*, *Approve remarks*) dabavo to cursor jya hoy tya variable mukay.
5. **Preview** (jamni baju) **example value** sathe batave chhe ("Sample"), asli manas na nahi.
6. **"Send this message ..."** switch: off karo to e channel par e message nahi jay.
7. **Save** (jyare badlav karyo hoy tyare j active). **Reset to default**: tamaro badlav kadhi platform no wording parat. **Send a test to me**: tamne j mokle chhe (floor ni andar; tamaro address test recipient na hoy to "Not sent: held" lakhay chhe).

**Dhyan:** subject / message ma raw placeholder (`{payload.task_title}`, `{term:task}`) dekhay chhe: chip dabavi ne j umervo, tene tamara haath thi na lakho (Stage B ma saral karvu).

**Mandatory message** (example "Your access was changed") ma switch off thati nathi.

---

## 4. Activity tab: shu thayu

**URL:** `/platform-services/communication?tab=activity`

- **Filter:** Search (recipient / message), **Any state**, **Any channel**, **Any module**, **From / To date**.
- **Table:** Time, Message, Channel, Sent to, **State**, Why, **Details**.

**State no matlab:**

| State (screen par) | Matlab |
|---|---|
| Waiting to be sent | Ranima, clock chalse tyare jashe |
| Sending | Atyare jaay chhe |
| **Handed to the mail server / SMS gateway / push service** | Server e swikaryo. **Delivered nathi.** |
| **Delivered**, **Read** | **Fakat WhatsApp** (Meta e kahyu) ane in-app ("In the person's inbox") |
| **Not sure it arrived** | Timeout thayo. **Kyarey automatic retry nahi** (be vakhat jay nahi mate) |
| Failed, Bounced | Nathi gayo (kaaran "Why" ma) |
| **Not sent** | Jaanbujh ne roki: example "This server only sends to the test recipients, and this person is not one of them, so the message is held." |

**Details:** bajuthi drawer: message, timeline, "why this account", **Retry** (fakat jyare safe hoy).

---

## 5. Rules tab: niyamo (fakat administrator)

**URL:** `/platform-services/communication?tab=rules`

| Vibhag | Shu |
|---|---|
| **How this organisation sends** | **Watching only** (navi screen na message record thay, jata nathi; juna raste jem chale chhe), **Test only** (fakat test recipient ne), **Live** (khara lokone). **Live tame j karo.** |
| **Safety floor** | Fakat vanchva: server e nakki karyu chhe, e screen par badlatu nathi |
| **Accounts** | Switch: "Use my group's account when this organisation has none" (default off) |
| **Daily limits** | E-mail / SMS / WhatsApp: ek divas ma maximum. Khali = limit nathi. "0 sent today" |
| **Quiet hours** | Switch "Hold messages during quiet hours" |
| **Test recipients** | Tamara be test recipient, **adha chhupavela** (m***@..., +91 ...592). Badalva .env ma, screen par nahi |
| **Messages people cannot switch off** | List (example "Your access was changed") |

Badlav pachi **Save rules**.

---

## 6. Module nu potanu view

`/platform-services/communication?module=hrms` (ane `talent`, `lms`, `competency`, `task`, `crm`, `organization`): e j screen, fakat fakat te module na messages / activity. Upar "HRMS · PLATFORM SERVICE". "Any module" filter chhupayelu hoy. (HR / LMS / Capability / Performance / Recruitment na potana screen ma "Communication" panel haju jodyu nathi: D22.)

---

## 7. My Profile > Notifications (darek manas)

**URL:** `/settings?s=notifications`

- **Upar:** juna "Email" section (Email me about anything + event by event).
- **Niche:** **"Where you get messages"**: darek message category (Your organisation, HR and people, Recruitment, Learning ...) mate channel (E-mail, In the app) ni switch. **Lock vala** ("Your organisation requires this message. Set by your organisation") badalay nahi.

---

## 8. Asli example (start to end)

1. Administrator login. `/platform-services/communication?tab=rules` > **Watching only** chhe te joi lo.
2. `?tab=messages` > **"A message to an employee"** > E-mail > Subject "Welcome" > Save.
3. Dev par mein "A message to an employee" ane "A reminder to finish a performance review" API thi (asli Communicator thi) banavya chhe. `?tab=activity` ma **4 row**: darek message ni "In the app: In the person's inbox" ane "E-mail: Not sent: ... held". (Dev par e j apeksha: floor enforce.) **HR ma "message to an employee" no button / dialog haju koi module screen ma mukyo nathi (D22)**: dialog banavyo chhe pan koi screen ma jodyo nathi.
4. **Details** > timeline vanchjo.
5. Jyare tame **Live** karsho ane clock chalu hase: e-mail "Handed to the mail server" dekhase. **Delivered nahi.**

---

## 9. Problem aave to

| Dekhay | Matlab | Shu karvu |
|---|---|---|
| "You don't have access to this screen" | Role ne Platform Services right nathi | D15 (administrator mate) |
| "Not sent: This server only sends to the test recipients..." | Safety floor | Normal. Live host par e nahi aave |
| Chip "Needs attention" / "Reconnect needed" | Account ma problem | Edit > password Replace > Test |
| "Not sure it arrived" | Timeout | Provider par joi lo; app e retry nathi karyu |
| "The delivery clock has never run..." | Clock chalto nathi | Server par `schedule:run` |
| Page khali / skeleton lamba time | Dev server dhimo | 1-2 minute rah joo |
