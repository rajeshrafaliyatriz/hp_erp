# Browser pass log


## HR, the Directory's two tabs: deactivate, Ex-employees, restore (1440 px)
  tabs: Employees 5 | Ex-employees 1
  address: "" (the Employees tab is the default and is left out)
  columns:  | EMPLOYEE | CENTER | DEPARTMENT | JOB ROLE | WEEKLY OFF | STATUS | ACTION
  the person is in the list: true
  "Status" filter still on the screen: yes (the table column)
  screenshot e30-directory-employees-tab-1440.png
  1440 wide in a 1440 px window: no sideways scroll on the page
  ok: the Employees tab: the two tabs with their numbers, the cards, the list
  menu: View Profile | Transfer | Deactivate
  screenshot e31-row-menu-1440.png
  ok: the row menu says Deactivate (not Suspend Access)
  question: Deactivate <first> <last>? Their login switches off now and they move to Ex-employees. Nothing is deleted, and you can restore their access later. Keep Deactivate
  the focused button: "Keep" (Keep, so Enter changes nothing)
  screenshot e32-deactivate-question-1440.png
  after Keep the person is still in Employees: true; tabs: Employees 5 | Ex-employees 1
  focus went back to the row's menu button: true
  ok: the question, and "Keep" changes nothing
  the server answered the write: 200
  tabs before: 
  tabs after: Employees 4 | Ex-employees 2
  notice: <first> <last> is deactivated and moved to Ex-employees. View
  the person has left the Employees list: true
  screenshot e33-deactivated-notice-1440.png
  ok: Deactivate: the notice, the moved numbers, the person leaves the list
  address: ?tab=ex
  tabs: Employees 4 | Ex-employees 2
  columns: EMPLOYEE | DEPARTMENT | JOB ROLE | LEFT ON | EXIT | ACCESS | ACTION
  the person's row: <first> <last> <e-mail> | product management | Finance Manager | 28 Dec 2026 | Resigned | Login off | 
  screenshot e34-ex-employees-tab-1440.png
  1440 wide in a 1440 px window: no sideways scroll on the page
  ok: "View" opens Ex-employees: the person is there, with Left on, Exit and Access
  banner: Ex-employee: left on 28 Dec 2026. Login off.
  screenshot e35-record-banner-1440.png
  ok: the record of an ex-employee opens with its banner and a Restore access button
  question: Restore access for <first> <last>? Their login switches back on and they return to Employees. Cancel Restore access
  screenshot e36-restore-question-1440.png
  notice: Access restored.
  tabs: Employees 5 | Ex-employees 1
  the person has left the Ex-employees list: true
  ok: Restore access from the banner: the question, then the person is back in Employees
  address: ""; the person is in the list: false; tabs: Employees 5 | Ex-employees 1
  ok: the Employees tab again: the person is back

## HR, the Directory's two tabs: deactivate, Ex-employees, restore (390 px)
  tabs: Employees 5 | Ex-employees 1
  address: "" (the Employees tab is the default and is left out)
  columns:  | EMPLOYEE | CENTER | DEPARTMENT | JOB ROLE | WEEKLY OFF | STATUS | ACTION
  the person is in the list: true
  "Status" filter still on the screen: yes (the table column)
  screenshot e30-directory-employees-tab-390.png
  390 wide in a 390 px window: no sideways scroll on the page
  ok: the Employees tab: the two tabs with their numbers, the cards, the list
  menu: View Profile | Transfer | Deactivate
  screenshot e31-row-menu-390.png
  ok: the row menu says Deactivate (not Suspend Access)
  question: Deactivate <first> <last>? Their login switches off now and they move to Ex-employees. Nothing is deleted, and you can restore their access later. Keep Deactivate
  the focused button: "Keep" (Keep, so Enter changes nothing)
  screenshot e32-deactivate-question-390.png
  after Keep the person is still in Employees: true; tabs: Employees 5 | Ex-employees 1
  focus went back to the row's menu button: true
  ok: the question, and "Keep" changes nothing
  the server answered the write: 200
  tabs before: 
  tabs after: Employees 4 | Ex-employees 2
  notice: <first> <last> is deactivated and moved to Ex-employees. View
  the person has left the Employees list: true
  screenshot e33-deactivated-notice-390.png
  ok: Deactivate: the notice, the moved numbers, the person leaves the list
  address: ?tab=ex
  tabs: Employees 4 | Ex-employees 2
  columns: EMPLOYEE | DEPARTMENT | JOB ROLE | LEFT ON | EXIT | ACCESS | ACTION
  the person's row: <first> <last> <e-mail> | product management | Finance Manager | 28 Dec 2026 | Resigned | Login off | 
  screenshot e34-ex-employees-tab-390.png
  390 wide in a 390 px window: no sideways scroll on the page
  ok: "View" opens Ex-employees: the person is there, with Left on, Exit and Access
  banner: Ex-employee: left on 28 Dec 2026. Login off.
  screenshot e35-record-banner-390.png
  ok: the record of an ex-employee opens with its banner and a Restore access button
  question: Restore access for <first> <last>? Their login switches back on and they return to Employees. Cancel Restore access
  screenshot e36-restore-question-390.png
  notice: Access restored.
  tabs: Employees 5 | Ex-employees 1
  the person has left the Ex-employees list: true
  ok: Restore access from the banner: the question, then the person is back in Employees
  address: ""; the person is in the list: true; tabs: Employees 5 | Ex-employees 1
  ok: the Employees tab again: the person is back
