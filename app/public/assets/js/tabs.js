// Améliore des sections rendues côté serveur sans remplacer leur contenu.
window.initTabs = function (tabList, onActivate = () => {}) {
  if (!tabList) return false;

  const tabs = Array.from(tabList.querySelectorAll('[aria-controls]'), (tab) => ({
    tab,
    panel: document.getElementById(tab.getAttribute('aria-controls')),
  }));
  if (tabs.length === 0 || tabs.some(({ panel }) => !panel)) return false;

  let activeIndex = -1;
  function activate(selectedIndex) {
    if (activeIndex === selectedIndex) return;
    activeIndex = selectedIndex;
    tabs.forEach(({ tab, panel }, index) => {
      const selected = index === selectedIndex;
      tab.setAttribute('aria-selected', String(selected));
      tab.tabIndex = selected ? 0 : -1;
      panel.hidden = !selected;
    });
    onActivate(tabs[selectedIndex].panel);
  }

  tabList.setAttribute('role', 'tablist');
  tabs.forEach(({ tab, panel }, index) => {
    tab.setAttribute('role', 'tab');
    panel.setAttribute('role', 'tabpanel');
    panel.setAttribute('aria-labelledby', tab.getAttribute('aria-labelledby') || tab.id);
    panel.tabIndex = 0;
    tab.addEventListener('click', (event) => {
      event.preventDefault();
      activate(index);
      tab.focus();
    });
    tab.addEventListener('keydown', (event) => {
      let next;
      switch (event.key) {
        case 'ArrowLeft': next = (index + tabs.length - 1) % tabs.length; break;
        case 'ArrowRight': next = (index + 1) % tabs.length; break;
        case 'Home': next = 0; break;
        case 'End': next = tabs.length - 1; break;
        case ' ': next = index; break;
        default: return;
      }
      event.preventDefault();
      activate(next);
      tabs[next].tab.focus();
    });
  });

  const defaultIndex = tabs.findIndex(({ tab }) => tab.hasAttribute('data-default-tab'));
  activate(defaultIndex < 0 ? 0 : defaultIndex);
  tabList.hidden = false;
  return true;
};
