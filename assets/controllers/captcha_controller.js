/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';

const WAIT_STEP_MS = 250;
const WAIT_MAX_MS = 15000;

/*
 * Captcha Turnstile (cadrage §5.8) — posé sur le <div class="cf-turnstile">. Un envoi parti avant que Cloudflare ait
 * produit le jeton (script encore en chargement, case « Je ne suis pas un robot » demandée) était refusé par le serveur
 * (« La vérification anti-robot a échoué ») : l'envoi attend le jeton, puis repart tout seul. Les boutons
 * `formnovalidate` (« Étape précédente ») ne sont pas retenus. Sans JavaScript, rien ne change (le serveur décide).
 */
export default class extends Controller {
    connect() {
        this.form = this.element.closest('form');
        this.guard = this.guard.bind(this);
        this.form?.addEventListener('submit', this.guard);
    }

    disconnect() {
        this.form?.removeEventListener('submit', this.guard);
        clearTimeout(this.timer);
    }

    guard(event) {
        if (event.submitter?.formNoValidate || '' !== this.token()) {
            return;
        }
        event.preventDefault();
        event.stopImmediatePropagation();
        if (this.waiting) {
            return;
        }
        this.waiting = true;
        this.say('Vérification anti-robot en cours, votre envoi part dans un instant…');
        const submitter = event.submitter;
        const started = Date.now();
        const poll = () => {
            if ('' !== this.token()) {
                this.waiting = false;
                this.say('');
                this.form.requestSubmit(submitter && this.form.contains(submitter) ? submitter : undefined);
            } else if (Date.now() - started >= WAIT_MAX_MS) {
                this.waiting = false;
                this.say('La vérification anti-robot n’a pas abouti. Si une case « Je ne suis pas un robot » apparaît ci-dessus, cochez-la, puis cliquez de nouveau sur le bouton.');
            } else {
                this.timer = setTimeout(poll, WAIT_STEP_MS);
            }
        };
        poll();
    }

    token() {
        return (this.element.querySelector('input[name="cf-turnstile-response"]')?.value ?? '').trim();
    }

    say(text) {
        if (!this.status) {
            this.status = document.createElement('p');
            this.status.className = 'tm-caption';
            this.status.setAttribute('role', 'status');
            this.element.after(this.status);
        }
        this.status.textContent = text;
        this.status.hidden = '' === text;
    }
}
