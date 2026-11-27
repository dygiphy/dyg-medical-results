/** Share the native form's explicit remembered-login choice with a separate provider POST. */
document.querySelectorAll('[data-dyg-identity-launch]').forEach((form) => {
    form.addEventListener('submit', () => {
        const choice = document.getElementById('dyg-stay-signed-in') || document.getElementById('dyg-rememberme');
        const field = form.querySelector('input[name="remember_me"]');
        if (choice && field) field.value = choice.checked ? '1' : '0';
    });
});

document.querySelectorAll('[data-dyg-identity-link]').forEach((link) => {
    link.addEventListener('click', () => {
        const choice = document.getElementById('dyg-stay-signed-in') || document.getElementById('dyg-rememberme');
        if (!choice) return;
        const launch = new URL(link.href, document.baseURI);
        launch.searchParams.set('remember_me', choice.checked ? '1' : '0');
        link.href = launch.href;
    });
});
