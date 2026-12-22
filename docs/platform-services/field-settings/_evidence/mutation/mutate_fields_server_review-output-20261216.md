# S5 server mutation evidence — 16 Dec 2026

Command:

```text
C:\Python313\python.exe -u docs/platform-services/field-settings/_evidence/mutation/mutate_fields_server_review.py
```

Raw output:

```text
baseline green: tests/Feature/Fields/FieldAuditTest.php, tests/Feature/Fields/FieldDefinitionApiTest.php, tests/Feature/Fields/FieldOlderValueRoutesTest.php, tests/Unit/Fields/AnswerValidatorTest.php
KILLED - M1 catalogue advertises detail and list as editor tabs - FieldDefinitionApiTest::test_the_catalogue_lists_every_record_an_administrator_may_set_fields_for, FieldDefinitionApiTest::test_every_screen_the_catalogue_advertises_opens_a_form_so_no_tab_of_the_editor_is_a_card_that_cannot_load
KILLED - M2 FieldService move ignores the field section - FieldDefinitionApiTest::test_up_and_down_move_a_field_among_the_fields_of_its_own_section_and_never_past_one_of_another_section, FieldDefinitionApiTest::test_a_hidden_field_of_the_same_section_is_stepped_over_and_one_of_another_section_is_never_a_neighbour
KILLED - M3 AnswerValidator accepts a leading-dot decimal such as .5 - FieldDefinitionApiTest::test_a_limit_must_be_a_plain_number_so_it_can_never_be_saved_and_then_limit_nothing
KILLED - M4 older route drops the record organisation rule - FieldOlderValueRoutesTest::test_a_record_of_another_organisation_reads_as_not_found, FieldOlderValueRoutesTest::test_answers_cannot_be_written_to_a_record_that_was_deleted
KILLED - M5 older route takes organisation from X-AI-Institute-Id - FieldOlderValueRoutesTest::test_the_organisation_is_the_token_owners_and_a_header_naming_another_is_ignored
KILLED - M6 older route skips the required-answer rule - FieldOlderValueRoutesTest::test_a_required_answer_cannot_be_blanked_through_the_older_route_either
KILLED - M7 older route skips the field role rule - FieldOlderValueRoutesTest::test_a_field_limited_to_certain_roles_is_not_shown_to_or_taken_from_another_role
KILLED - M8 older route skips the sensitive-answer audit rule - FieldOlderValueRoutesTest::test_a_sensitive_answer_saved_through_the_older_route_keeps_its_value_out_of_the_audit_rows
KILLED - M9 FieldAudit treats a sensitive answer as ordinary - FieldAuditTest::test_a_sensitive_answer_is_recorded_as_a_change_and_its_value_is_in_no_table
files restored byte for byte: True
9 of 9 killed; no survivors []
```

Baseline characterization after adding the legacy sensitive-answer test:

```text
OK (17 tests, 111 assertions)
finished with exit 0
```

The first baseline attempt used the older-route administrator to create a field and failed with HTTP 403 instead of 201; the fixture was corrected to create with `fieldsAdmin()` and save through the older route. The successful baseline and mutation run are the evidence for S5.
