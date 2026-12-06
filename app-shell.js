(function () {
  function initAegisAppShell() {
    const views = Array.from(document.querySelectorAll('.app-view'));
    const navLinks = Array.from(document.querySelectorAll('.sidebar .menu a[href^="#"]'));
    const breadcrumbTitle = document.getElementById('activeViewLabel');
    const sidebar = document.querySelector('.sidebar');
    const sidebarToggle = document.getElementById('sidebarToggle');
    const modeButtons = Array.from(document.querySelectorAll('[data-view-mode]'));

    // Populate user badge from sessionStorage
    const userLabel = document.getElementById('topbarUserLabel');
    const roleLabel = document.getElementById('topbarRoleLabel');
    const currentUser = sessionStorage.getItem('currentUser') || 'Portal User';
    const currentRole = sessionStorage.getItem('role') || 'member';
    if (userLabel) userLabel.textContent = currentUser;
    if (roleLabel) {
      roleLabel.textContent = currentRole === 'admin'
        ? 'Admin'
        : currentRole === 'nurse'
          ? 'Nurse'
          : 'Student';
    }

    function isVisibleForRole(sectionEl) {
      if (!sectionEl) return false;
      if (sectionEl.classList.contains('admin-only') && currentRole !== 'admin') {
        return false;
      }
      return true;
    }

    function getDefaultViewId() {
      const hashId = (window.location.hash || '').replace(/^#/, '');
      if (hashId) {
        const candidate = document.getElementById(hashId);
        if (candidate && candidate.classList.contains('app-view') && isVisibleForRole(candidate)) {
          return hashId;
        }
      }
      const firstAllowed = views.find(v => isVisibleForRole(v));
      return firstAllowed ? firstAllowed.id : (views[0]?.id || '');
    }

    function activateView(viewId, updateHash = false) {
      const target = document.getElementById(viewId);
      if (!target || !target.classList.contains('app-view') || !isVisibleForRole(target)) {
        return;
      }

      views.forEach(v => v.classList.toggle('is-view-active', v.id === viewId));

      navLinks.forEach(link => {
        const targetId = (link.getAttribute('href') || '').replace(/^#/, '');
        link.classList.toggle('is-active', targetId === viewId);
      });

      if (breadcrumbTitle) {
        const heading = target.querySelector('.section-header h1, .section-header h2, h1, h2');
        breadcrumbTitle.textContent = heading ? heading.textContent.trim() : viewId;
      }

      if (updateHash && window.location.hash !== `#${viewId}`) {
        history.replaceState(null, '', `#${viewId}`);
      }

      if (viewId === 'dashboard' && typeof window.ctuRefreshChart === 'function') {
        requestAnimationFrame(() => window.ctuRefreshChart());
      }

      sidebar?.classList.remove('is-mobile-open');
    }

    function setViewMode(mode) {
      const focused = mode !== 'all';
      document.body.classList.toggle('aegis-focused', focused);
      modeButtons.forEach(btn => {
        btn.classList.toggle('is-active', btn.dataset.viewMode === (focused ? 'focused' : 'all'));
      });
      if (focused) {
        activateView(getDefaultViewId(), false);
      } else if (typeof window.ctuRefreshChart === 'function') {
        requestAnimationFrame(() => window.ctuRefreshChart());
      }
    }

    // Wire all in-page anchor links (sidebar, hero buttons, overview cards)
    document.querySelectorAll('a[href^="#"], [data-jump-view]').forEach(trigger => {
      trigger.addEventListener('click', (event) => {
        const viewId = trigger.dataset.jumpView || (trigger.getAttribute('href') || '').replace(/^#/, '');
        const section = document.getElementById(viewId);
        if (section && section.classList.contains('app-view')) {
          if (document.body.classList.contains('aegis-focused')) {
            event.preventDefault();
          }
          activateView(viewId, true);
        }
      });
    });

    modeButtons.forEach(btn => {
      btn.addEventListener('click', () => setViewMode(btn.dataset.viewMode));
    });

    sidebarToggle?.addEventListener('click', () => {
      sidebar?.classList.toggle('is-mobile-open');
    });

    window.addEventListener('hashchange', () => {
      const id = (window.location.hash || '').replace(/^#/, '');
      if (id) activateView(id, false);
    });

    window.aegisActivateView = activateView;
    setViewMode('focused');
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initAegisAppShell);
  } else {
    initAegisAppShell();
  }
})();
