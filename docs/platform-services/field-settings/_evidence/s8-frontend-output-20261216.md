# S8 frontend output — 16 December 2026

## Red first

Command:

```text
node --import tsx --test lib/fields/employee-directory.test.tsx
```

Raw failing assertion:

```text
not ok 1 - asks the server to sort by a custom number when its column header is clicked, then reverses it
error: 'a custom field header is a sortable button'
...
1..3
# tests 3
# suites 3
# pass 2
# fail 1
```

## Green

Command:

```text
node --import tsx --test lib/fields/employee-directory.test.tsx lib/fields/list-params.test.ts
```

Raw result:

```text
  ok - keeps the search when a person is suspended: the list is read again with what is typed in the box, not with the first render’s empty filters
  ok - holds the answers of every custom field, and makes text that starts like a formula safe to open in Excel
  ok - asks the server to sort by a custom number when its column header is clicked, then reverses it
  ok - names each condition by its field id, in the form the server reads
  ok - does not send a condition that is empty, only spaces, or not keyed by a field id
  ok - trims what was typed
  ok - sends nothing for nothing
  ok - keeps a value that looks like a key, a bracket or a query string as one value
  ok - names one custom field and a direction beside the filter parameter
  ok - does not send a malformed field id or direction

1..5
# tests 10
# suites 5
# pass 10
# fail 0
# cancelled 0
# skipped 0
# todo 0
```
