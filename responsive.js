(function () {
    const sidebars = [
        {
            sidebar: document.getElementById('superadmin-sidebar'),
            navigation: '.superadmin-nav',
            label: 'Director navigation'
        },
        {
            sidebar: document.getElementById('sidebar'),
            navigation: '.nav',
            label: 'Admin navigation'
        },
        {
            sidebar: document.getElementById('adviser-sidebar'),
            navigation: '.adviser-nav',
            label: 'Adviser navigation'
        }
    ];

    sidebars.forEach(function (item) {
        if (!item.sidebar) {
            return;
        }

        document.body.classList.add('responsive-has-sidebar');

        const navigation = item.sidebar.querySelector(item.navigation);
        if (!navigation) {
            return;
        }

        const button = document.createElement('button');
        button.className = 'responsive-sidebar-toggle';
        button.type = 'button';
        button.textContent = 'Menu';
        button.setAttribute('aria-label', item.label);
        button.setAttribute('aria-expanded', 'false');

        button.addEventListener('click', function () {
            const isOpen = item.sidebar.classList.toggle('responsive-menu-open');
            button.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
            button.textContent = isOpen ? 'Close menu' : 'Menu';
        });

        item.sidebar.insertBefore(button, navigation);
    });
})();
