# Browser smoke test (2.4.0 P1.4)

Loads every page of the console and fails on any page error. It catches the class of bug that API tests cannot, such as a Dashboard line that throws when a module is off.

## Setup (local dev site only, throwaway data)
1. Create a throwaway company and an `it_admin` user with a random password: `Tenants::create`, one `admin_users` row with `local_login = 1`, one managed asset, one snapshot. Never use real companies or users, and keep the password out of chat and out of the repository.
2. Sign in at `http://127.0.0.1:81/2026/saip/login` in the browser pane.

## Run
In the page console (or the browser tool), start the loop in the background and read the result after about a minute (a hidden pane throttles timers):

```js
window.__errs = []; window.addEventListener('error', e => window.__errs.push(e.message));
window.__smoke = { done: false, out: [] };
(async () => {
  for (const k of Object.keys(TABS)) {
    window.__errs.length = 0; location.hash = '#' + k;
    await new Promise(r => setTimeout(r, 1300));
    const v = document.getElementById('view'), a = v.querySelector('.alert-danger');
    window.__smoke.out.push({ tab: k, alert: a ? a.textContent.trim().slice(0, 140) : '', errs: window.__errs.slice(0, 3), len: v.innerText.length });
  }
  window.__smoke.done = true;
})();
// later: window.__smoke.out.filter(o => o.alert || o.errs.length || o.len < 20)
```

Expected, not defects: `companies` and `authentication` show "Your role does not permit this action" for an `it_admin`; `downloads` shows an information notice. A page that shows blank for a moment is a timing artefact: re-check it with a longer wait.

## Module-off runs
Switch modules off for the throwaway company with `Licensing::set($tenant, $module, false, null, 'smoke')` (all of them, then each one alone), reload `/` and check that `#view` shows the Dashboard with no `.alert-danger`.

## Last run (P1.4)
54 pages with all modules on: no page errors. Dashboard with all modules off, and with each of the seven modules off alone: renders. One defect found and fixed: `setBadges` in `assets/app.js` assumed menu badges that do not exist when a module is not licensed, so a company with no modules could not open the Dashboard.

## Clean up
Delete the throwaway user, company and its rows (leave the audit log alone) and sign out.
