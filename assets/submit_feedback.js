/*
 * Retour visuel immédiat à l'envoi de tout formulaire : le bouton cliqué passe « en cours » (aria-busy, curseur
 * d'attente, spinner CSS) et un second clic ne renvoie pas le formulaire. Écoute en phase de bouillonnement sur le
 * document : un envoi annulé par un contrôleur (captcha en attente, validation) n'est pas marqué.
 * Remise à zéro au retour arrière (bfcache), à la fin d'un envoi Turbo, et au bout de 15 s par sécurité
 * (téléchargement de fichier : la page ne change pas).
 */
const SAFETY_MS = 15000;

const release = (button) => {
    button.removeAttribute('aria-busy');
    delete button.dataset.tmBusy;
};

document.addEventListener('submit', (event) => {
    const form = event.target;
    if (event.defaultPrevented || !(form instanceof HTMLFormElement) || 'dialog' === form.method) {
        return;
    }
    const button = event.submitter ?? form.querySelector('button[type="submit"], button:not([type])');
    if (!(button instanceof HTMLElement)) {
        return;
    }
    if ('1' === button.dataset.tmBusy) {
        event.preventDefault(); // double clic : l'envoi est déjà parti
        return;
    }
    button.dataset.tmBusy = '1';
    button.setAttribute('aria-busy', 'true');
    setTimeout(() => release(button), SAFETY_MS);
});

const releaseAll = () => document.querySelectorAll('[data-tm-busy]').forEach(release);
window.addEventListener('pageshow', releaseAll);
document.addEventListener('turbo:submit-end', releaseAll);
document.addEventListener('turbo:load', releaseAll);
