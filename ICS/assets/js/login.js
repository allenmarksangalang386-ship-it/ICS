const loginForm = document.getElementById('login-form');
if (loginForm) {
    loginForm.addEventListener('submit', function () {
        document.getElementById('login-loading').hidden = false;
        document.body.classList.add('is-loading');
    });
}

const memberDrawerToggle = document.querySelector('.member-drawer-toggle');
const memberDrawer = document.getElementById('member-drawer');
const memberDrawerClose = document.querySelector('.member-drawer-close');

if (memberDrawerToggle && memberDrawer && memberDrawerClose) {
    function closeMemberDrawer() {
        memberDrawer.classList.remove('is-open');
        memberDrawer.setAttribute('aria-hidden', 'true');
        memberDrawer.inert = true;
        memberDrawerToggle.setAttribute('aria-expanded', 'false');
        memberDrawerToggle.focus();
    }

    function openMemberDrawer() {
        memberDrawer.inert = false;
        memberDrawer.setAttribute('aria-hidden', 'false');
        memberDrawerToggle.setAttribute('aria-expanded', 'true');
        window.requestAnimationFrame(function () {
            memberDrawer.classList.add('is-open');
            memberDrawerClose.focus();
        });
    }

    memberDrawerToggle.addEventListener('click', function () {
        if (memberDrawerToggle.getAttribute('aria-expanded') === 'true') {
            closeMemberDrawer();
        } else {
            openMemberDrawer();
        }
    });
    memberDrawerClose.addEventListener('click', closeMemberDrawer);
    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape' && memberDrawerToggle.getAttribute('aria-expanded') === 'true') {
            closeMemberDrawer();
        }
    });
}
