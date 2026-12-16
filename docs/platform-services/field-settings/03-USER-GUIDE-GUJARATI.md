# Field settings: kem vaparvu (saral Gujarati, English akshar ma)

16 Dec 2026. Aa guide **tamara dev front end** par chale chhe. Niche "tamaro address" = tamara front end no address (jem ke `http://localhost:3000`). Pehla aa guide tame pote follow karo; je jagya e atko te mane kaho.

**Kone login karvu:** potani organisation na **Administrator** (field banavva mate). "All organisations" ne offer karva mate **platform owner**.

---

## 1. Navo field banavo (Employee, example: "Emergency contact number")

1. Tamaro address + `/platform-services/fields-configuration` kholo. (Athva 9-grid > Platform services > Field settings.)
2. Upar record ma **Employee** pasand karo. Niche be tab dekhashe: **Add employee** ane **Edit employee**.
3. Je section ma field joiye (jem ke **Address**), tema **Add field** dabavo.
4. Jamni baju panel khule. Bharo:
   - **Name:** `Emergency contact number`
   - **Type:** `Phone number`
   - **Required:** band (pachhi tame chalu kari shako)
   - **Who gets it:** `Only <tamari organisation>`
5. **Save and show** dabavo.

**Apeksha:** panel ma ek line aave: *Saved. "Emergency contact number" is now on Add employee and Edit employee.* Row ma field dekhay.

Direct link (pasand karelo form khule): `/platform-services/fields-configuration?entity=tbluser&surface=create`

## 2. Add employee ma tapaso

1. `/module/organizational-management/user-management/employee-directory` kholo.
2. **Add employee** dabavo. Je step ma tame field mukyo (Address), te step ma **Emergency contact number** dekhashe.
3. Khotu number lakho (`abc`) ane **Next** dabavo: sawal ni baju ma lakhan aave. Sacho number lakho (`+91 98200 11111`), employee banavo.

**Apeksha:** employee bane; "Create" pachhi koi "Its custom fields were NOT saved" lakhan na aave.

## 3. Edit employee, Directory ane Export

1. Directory ma employee > **Edit**. Field tena bhag ma dekhay. Number badlo, Save karo. Pheraphar fakt tame badlayelo answer j jay chhe.
2. Directory ni table ma custom column dekhay (window motu hoy to vadhare column). **Export** ma badha custom field nu column aave chhe.

## 4. Leave ma

1. Editor ma record **Leave request** pasand karo, ek field banavo (example: `Contact during leave`, Type `Phone number`).
2. `/module/hrms/hrit/leave-management/leave-requests?apply=1` kholo. **Reason** ni niche "Additional details" ma field dekhay.

## 5. Biji organisation ma na dekhay (isolation)

Biji organisation na Administrator thi login karo; Directory > Add employee ma **Emergency contact number** **dekhavu na joiye**. (Aa tamari organisation nu j chhe.)

## 6. Badha ne offer karo (platform owner)

1. Platform owner thi login, field ni row kholo, **Offer to all organisations** dabavo, pachhi confirm.
2. Biji organisation na Administrator: editor ma **Offered by the platform** ni pattee ma te field dekhay; te potani marji thi ON kare. ON na kare tya sudhi tena form ma dekhay nahi. Value darek organisation ni potani j rahe.

## 7. Hide karo, answers sachvay

1. Field kholo > **Hide from forms** > **Hide field**.
2. Add / Edit employee ma te field have dekhay nahi. Saved answers rahe chhe.
3. Editor ma **Hidden (1)** kholo > **Show again**: field pacho aave, answers sathe.

---

**Je aa guide ma na chale tema:** screen no screenshot ane URL mane aapo. Je hu verify kari shakyo nathi te `01-REPORT-GUJARATI.md` ma "verify nathi thayu" ni yadi ma chhe.
