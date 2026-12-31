# ESO Agent: task assign thay, agent ESO pramane kaam kare

## Ek line ma

Job role task mate je ESO (kaam karvani rit) pehla thi bane chhe, tene have agent pan follow kare chhe. Navu ESO system nathi banavyu.

## Chain

1. Job role task ne AI classify kare: human, human + agent, ke agent. (pehla thi hatu)
2. Te task no ESO bane, manas review kari ne Publish kare. (pehla thi hatu)
3. Manager task assign kare. Employee My Tasks ma ESO jue, PDF / Markdown le. (pehla thi hatu)
4. **Navu:** employee "Let the agent do this task" dabave. Agent ESO pramane result lakhe, result check thay, employee approve kare, task complete thay.

## Suraksha na niyam (code ma chhe, AI par nirbhar nathi)

- Fakt **Published** ESO follow thay.
- "Human only" task agent nahi le.
- ESO na human steps hamesha manas mate rahe.
- Agent kai mokli, badli ke delete nathi shakto. Fakt result lakhe chhe.
- Task complete karvani e j hayat rit vapray chhe, etle permission ane audit e j rahe.
- Approval vagar fakt tyare: agent mode + Low risk + koi human step nahi.
- Employee chalave tyare agent fakt tena potana tasks jue.

## Demo (10 minute)

Taiyari: G2G backend ane frontend local chalu, organisation 6.

1. Task assign karo. Title **bilkul** aa lakho: `Conduct root cause analysis to explore possible solutions`. Assignee: **Infrastructure Support Engineer** (testing mate potane). Aa duty no ESO pehla thi Published chhe.
2. Assignee thi login kari My Tasks ma task kholo, "How to do this" tab. ESO ane niche **Agent** box dekhase.
3. Box khali rakhi ne button dabavo. Agent ne logs joiye chhe, etle "needs more information" aavvu joiye.
4. Box ma aa (banaveli) mahiti nakho ne Run again:

   > Incident: internal intranet portal was slow 3 times this week between 10 and 11 AM. Logs: database connection pool reached its limit of 50 each time. Monitoring: CPU 40%, memory normal. Configuration: pool limit was changed from 100 to 50 last Monday. Not a critical system.

5. "Ready for your approval" aavse, sathe "Still yours to do" ma human steps.
6. **Approve and complete the task** dabavo. Task fari kholo: status Completed, result remarks ma.

AI no jawab darek vakhte thodo alag hoy shake. Step 3 ane 5 ma status alag aave to screenshot lo.

## Sir na sambhavit sawal

**Navu shu banavyu?** ESO ane agent vachche ni kadi. Baaki badhu hayat.

**Agent bhul kare to?** Ena pase badalvanu koi tool nathi. Manas approve na kare tya sudhi task complete nathi thato.

**Puru autonomous kyare?** Low risk, agent mode vala Published ESO par. Atyare evo koi ESO nathi. Aakha data ma fully autonomous classified tasks matra 5 chhe.

**K-12, EB, HE?** Rit e j rahese. Pehla G2G ma saabit karvu.

## Haju nathi

- Task assign thata j agent jaate sharu thatu nathi; button dabavvu pade chhe.
- Task-competency link khali chhe, etle complete thay to pan competency evidence lakhatu nathi.
- Real AI ane browser ma haju test nathi thayu.

---

## Navu: ek common "Run ESO" rasto (badha agent mate)

Pehla fakt My Tasks drawer no agent ESO vaparto hato. Have tran jagya e ek j service (`EsoRunService`) vapraay chhe:

| Kyan | ESO kevi rite lagu pade |
| --- | --- |
| My Tasks drawer | Task na duty no Published ESO chalave |
| "Do the tasks of this job role" | Je task no Published ESO hoy te ESO pramane thay. Card par `Done by ESO #8 v2` ke `No published ESO` dekhay |
| AI engine / daily / personal agent | Requirement ma task ke ESO nu puru naam hoy to engine e j ESO runner thi kaam kare: koi saval nahi, kai badle nahi. Administrator na agent pase `eso.list` ane `eso.run` tool pan chhe |

### Job role agent no test (2 minute)

1. AI Engine kholo ane **Infrastructure Support Engineer** role na tasks chalavo.
2. "Conduct root cause analysis to explore possible solutions" task par `Done by ESO #8` dekhase. Incident ni mahiti na hoy etle **Not done, "Missing: ..."** aavi shake. Agent mahiti vagar kaam banavi nathi aapto.
3. Baki na task par `No published ESO` dekhase.

### Engine agent no test

AI Engine ma lakho: `Conduct root cause analysis to explore possible solutions. Server stopped on 30 Dec for 45 minutes. Log showed "No space left on device". /var disk went from 70% to 100% after the 1 Dec release turned on debug logging.`

### Sir ne kehvani ek line

> "Agent have potani rite kaam nathi karto. Je kaam no approved ESO chhe, te kaam ESO pramane j kare chhe, pachhi bhale agent game te hoy."

### Haju baki

- Fakt 1 ESO Published chhe (#8). Vadhu task mate ESO generate, review ane publish karva pade.
- Engine agent ma ESO nu naam shabdashah male to j lagu pade. Andaaz thi nathi lagadto.
- Task assign thata j agent aape aap sharu thato nathi.
- ESO na result thi competency (KASBA) update thati nathi.
