# dial-codes.json: where it comes from

- Built on 23 Dec 2026 from the `libphonenumber-js` package, version 1.13.19 (licence MIT; its data is Google's libphonenumber metadata, licence Apache-2.0), installed with `npm install --ignore-scripts` in an empty scratch folder outside both repositories.
- Script: reads `metadata.min.json` (`countries[ISO][0]` = the main calling code), keeps only ISO codes that exist in `resources/data/locations/countries.json`, writes `{ "IN": "+91", ... }`.
- Result: 243 countries. Left out because the phone metadata has no calling code: AQ, BV, GS, HM, PN, TF, UM (uninhabited or territory entries). The metadata's AC and TA are not in `countries.json`, so they are dropped.
- Shared codes are normal: +1 serves many countries. The picker must show the country name beside the code.
- This is reference data, not personal data. It has no tenant column and is read-only.
