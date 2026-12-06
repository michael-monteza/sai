'use strict';
/* Adoption and Reports are drill-down pages of the single Dashboard (menu item "Dashboard", #overview).
   This only adds a "Back to Dashboard" link above them. */
(function () {
  for (const k of ['adoption', 'reports']) {
    const orig = window[k];
    window[k] = async () => { await orig(); $('#view').insertAdjacentHTML('afterbegin', '<a href="#overview" class="small d-inline-block mb-2"><i class="fa-solid fa-arrow-left"></i> Back to Dashboard</a>'); };
    TABS[k] = window[k];
  }
})();
