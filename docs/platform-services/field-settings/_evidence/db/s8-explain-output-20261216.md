# S8 dev EXPLAIN — 16 December 2026

Command:

```text
C:\xampp\php\php.exe docs/platform-services/field-settings/_evidence/db/s8-explain.php
```

Raw output:

```text
connection=mysql
server=10.11.9-MariaDB-log
field_type=text field_id=3 organisation=6
plan_rows=2
{"id":1,"select_type":"PRIMARY","table":"u","type":"ref","possible_keys":"tbluser_sub_institute_id_index,tbluser_location_idx","key":"tbluser_sub_institute_id_index","key_len":"9","ref":"const","rows":"21"}
{"id":2,"select_type":"DEPENDENT SUBQUERY","table":"cfv","type":"eq_ref","possible_keys":"g2g_cfv_record_field_unique,g2g_cfv_record_idx,g2g_cfv_tenant_field_idx","key":"g2g_cfv_record_field_unique","key_len":"274","ref":"const,hp_erp.u.id,const","rows":"1"}
```

The script sets the dev session read-only, selects an existing active employee number/date/text field, and prints no answer values. It was not run against `live`/db3.
