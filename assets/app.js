/*
 * Welcome to your app's main JavaScript file!
 *
 * We recommend including the built version of this JavaScript file
 * (and its CSS file) in your base layout (base.html.twig).
 */

// any CSS you import will output into a single css file (app.css in this case)

import './styles/app.scss';
import 'bootstrap-icons/font/bootstrap-icons.css'

// start the Stimulus application
import './bootstrap'
window.bootstrap = require('bootstrap/dist/js/bootstrap.bundle.min')

import './js/vendor/OverlayScrollbars.min'
import './js/vendor/clamp.min'

import './js/base/init'
import './js/common'
import './js/scripts'
import './js/base/loader'
import { initNavScroll } from './js/base/nav-scroll'

var toastElList = [].slice.call(document.querySelectorAll('.toast'))
var toastList = toastElList.map(function (toastEl) {
  return new bootstrap.Toast(toastEl)
})

var tooltipTriggerList = [].slice.call(document.querySelectorAll('[data-bs-toggle="tooltip"]'))
var tooltipList = tooltipTriggerList.map(function (tooltipTriggerEl) {
  return new bootstrap.Tooltip(tooltipTriggerEl, {placement: 'bottom'})
})

/* AlpineJs */
import Alpine from 'alpinejs'
window.Alpine = Alpine

function createOrebutFilter(initialTag = 'all') {
  return {
    search: '',
    tag: initialTag,
    visibleCounts: {},
    _rootEl: null,
    init() {
      this._rootEl = this.$el;
      this.refreshCounts();
      this.$watch('search', () => this.refreshCounts());
      this.$watch('tag', () => this.refreshCounts());
    },
    isFiltered() {
      return this.search.trim() !== '' || this.tag !== 'all';
    },
    resetFilters() {
      this.search = '';
      this.tag = 'all';
    },
    matchesElement(el) {
      const tags = (el.dataset.tags || '').split(' ').filter(Boolean);
      const matchTag = this.tag === 'all' || tags.includes(this.tag);
      const query = this.search.trim().toLowerCase();
      const matchSearch = query === '' || (el.dataset.search || '').includes(query);
      return matchTag && matchSearch;
    },
    refreshCounts() {
      const rootEl = this._rootEl || this.$el;
      if (!rootEl) {
        return;
      }
      this.$nextTick(() => {
        const counts = {};
        rootEl.querySelectorAll('[data-filter-pane]').forEach((pane) => {
          let visible = 0;
          pane.querySelectorAll('[data-search]').forEach((item) => {
            if (this.matchesElement(item)) {
              visible++;
            }
          });
          counts[pane.dataset.filterPane] = visible;
        });
        this.visibleCounts = counts;
      });
    },
    visibleCount(paneId, fallback = 0) {
      return Object.prototype.hasOwnProperty.call(this.visibleCounts, paneId)
        ? this.visibleCounts[paneId]
        : fallback;
    },
    isEmptyPane(paneId) {
      return this.isFiltered() && this.visibleCount(paneId, 1) === 0;
    },
  };
}

window.orebutFilter = createOrebutFilter;
Alpine.data('orebutFilter', () => createOrebutFilter());

Alpine.start()

import './js/alpinejs/getUpdateRessource'
import './js/alpinejs/getUpdateSae'
import './js/alpinejs/getUpdatePreconisation'
import './js/alpinejs/getUpdateStructure'
import './js/alpinejs/getUpdateVolumesHoraires'

// Without jQuery
// Define a convenience method and use it
const ready = (callback) => {
  if (document.readyState != "loading") callback();
  else document.addEventListener("DOMContentLoaded", callback);
}

ready(() => {
  /* Do things after DOM has fully loaded */
  toastList.forEach((toast) => {
    toast.show()
  })

  // Indicateurs de scroll du menu de navigation
  initNavScroll()

  const tabContainer = document.getElementById('lineTitleTabsContainer');
  if (tabContainer) {
    const tabLinks = tabContainer.querySelectorAll('[data-bs-toggle="tab"]');
    const hash = window.location.hash;
    if (hash) {
      const targetTab = Array.from(tabLinks).find((link) => (link.getAttribute('href') || link.dataset.bsTarget) === hash);
      if (targetTab) {
        bootstrap.Tab.getOrCreateInstance(targetTab).show();
      }
    }
    tabLinks.forEach((link) => {
      link.addEventListener('shown.bs.tab', (event) => {
        const targetHref = event.target.getAttribute('href') || event.target.dataset.bsTarget;
        if (targetHref && targetHref.startsWith('#')) {
          history.replaceState(null, '', targetHref);
        }
      });
    });
  }

  document.querySelectorAll('.changeSemestreRessources').forEach((elem) => {
    elem.addEventListener('click', updateBoutonRessource)
  })

  function updateBoutonRessource(e) {
    const sem = e.currentTarget.dataset.semestre;
    const btn = document.getElementById('boutonAddRessource');
    if (btn && sem) {
      btn.setAttribute('href', Routing.generate('formation_apc_ressource_new', {semestre: sem}));
    }
  }
  document.querySelectorAll('.changeSemestreSae').forEach((elem) => {
    elem.addEventListener('click', updateBoutonSae)
  })

  function updateBoutonSae(e)
  {
    const sem = e.currentTarget.dataset.semestre;
    const btn = document.getElementById('boutonAddSae');
    if (btn && sem) {
      btn.setAttribute('href', Routing.generate('formation_apc_sae_new', {semestre: sem}));
    }
  }

});



