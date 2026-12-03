/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';

/*
 * Photo de profil du client : aperçu immédiat, photo réduite dans le navigateur (1024 px, JPEG) pour un envoi léger
 * quelles que soient les limites du serveur, envoi sans rechargement, puis suivi de l'analyse antivirus jusqu'à
 * l'affichage de la photo définitive. Sans JavaScript, le formulaire s'envoie normalement (bouton dans <noscript>).
 */
const MAX_SIDE = 1024;
const QUALITY = 0.88;
const TYPES = ['image/jpeg', 'image/png', 'image/webp'];
const POLL_MS = 2500;
const POLL_MAX = 48; // 2 minutes : au-delà, la photo s'affichera au prochain passage sur la page

export default class extends Controller {
    static targets = ['form', 'input', 'image', 'initials', 'status'];
    static values = { stateUrl: String, showUrl: String, state: String, maxBytes: Number };

    connect() {
        if ('pending' === this.stateValue) {
            this.setBusy(true);
            this.say('Vérification antivirus de votre photo en cours…');
            this.poll();
        } else if ('rejected' === this.stateValue) {
            this.say('Votre dernière photo a été refusée par l’analyse antivirus : choisissez-en une autre.', true);
        }
    }

    disconnect() {
        clearTimeout(this.timer);
        this.revoke();
    }

    async choose() {
        const file = this.inputTarget.files?.[0];
        if (!file) {
            return;
        }
        if (!TYPES.includes(file.type)) {
            this.say('Format non accepté : JPG, PNG ou WebP.', true);
            this.inputTarget.value = '';
            return;
        }
        clearTimeout(this.timer);
        this.preview(URL.createObjectURL(file));
        this.setBusy(true);
        this.say('Envoi de la photo…');

        const upload = await this.shrink(file);
        if (this.maxBytesValue > 0 && upload.size > this.maxBytesValue) {
            this.fail('Photo trop lourde : choisissez une image plus légère.');
            return;
        }
        const data = new FormData(this.formTarget);
        data.set('avatar', upload, upload.name);
        try {
            const response = await fetch(this.formTarget.action, { method: 'POST', body: data, headers: { Accept: 'application/json' }, credentials: 'same-origin' });
            const result = await response.json().catch(() => ({ ok: false, message: 'L’envoi de la photo a échoué : réessayez.' }));
            if (!response.ok || !result.ok) {
                this.fail(result.message);
                return;
            }
            this.say(result.message);
            'ready' === result.state ? this.showFinal() : this.poll();
        } catch {
            this.fail('Connexion interrompue : la photo n’a pas été envoyée, réessayez.');
        } finally {
            this.inputTarget.value = '';
        }
    }

    /** Réduit les grandes photos (appareils récents : 3 à 8 Mo) ; garde le fichier d'origine si c'est impossible. */
    async shrink(file) {
        try {
            const bitmap = await createImageBitmap(file, { imageOrientation: 'from-image' });
            const ratio = Math.min(1, MAX_SIDE / Math.max(bitmap.width, bitmap.height));
            if (1 === ratio && file.size < 1024 * 1024) {
                bitmap.close();
                return file;
            }
            const canvas = document.createElement('canvas');
            canvas.width = Math.round(bitmap.width * ratio);
            canvas.height = Math.round(bitmap.height * ratio);
            canvas.getContext('2d').drawImage(bitmap, 0, 0, canvas.width, canvas.height);
            bitmap.close();
            const blob = await new Promise((resolve) => canvas.toBlob(resolve, 'image/jpeg', QUALITY));

            return blob ? new File([blob], file.name.replace(/\.[^.]+$/, '') + '.jpg', { type: 'image/jpeg' }) : file;
        } catch {
            return file;
        }
    }

    poll(attempt = 0) {
        this.timer = setTimeout(async () => {
            try {
                const response = await fetch(this.stateUrlValue, { headers: { Accept: 'application/json' }, cache: 'no-store', credentials: 'same-origin' });
                const { state } = await response.json();
                if ('ready' === state) {
                    this.showFinal();
                    return;
                }
                if ('rejected' === state || null === state) {
                    this.fail('rejected' === state ? 'Photo refusée par l’analyse antivirus : choisissez-en une autre.' : 'La photo n’a pas pu être enregistrée : réessayez.');
                    return;
                }
            } catch {
                // réseau momentané : on réessaie au prochain tour
            }
            if (attempt + 1 < POLL_MAX) {
                this.poll(attempt + 1);
            } else {
                this.setBusy(false);
                this.say('La vérification prend plus de temps que prévu : votre photo s’affichera à votre prochaine visite.');
            }
        }, POLL_MS);
    }

    showFinal() {
        const image = new Image();
        image.onload = () => {
            this.preview(image.src, false);
            this.setBusy(false);
            this.say('Votre photo est à jour.');
        };
        image.onerror = () => this.poll();
        image.src = `${this.showUrlValue}?v=${Date.now()}`;
    }

    preview(src, temporary = true) {
        this.revoke();
        if (temporary) {
            this.objectUrl = src;
        }
        this.imageTarget.src = src;
        this.imageTarget.hidden = false;
        if (this.hasInitialsTarget) {
            this.initialsTarget.hidden = true;
        }
    }

    fail(message) {
        clearTimeout(this.timer);
        this.revoke();
        this.setBusy(false);
        if (this.imageTarget.dataset.original) {
            this.imageTarget.src = this.imageTarget.dataset.original;
        } else {
            this.imageTarget.hidden = true;
            this.imageTarget.removeAttribute('src');
            if (this.hasInitialsTarget) {
                this.initialsTarget.hidden = false;
            }
        }
        this.say(message || 'L’envoi de la photo a échoué : réessayez.', true);
    }

    revoke() {
        if (this.objectUrl) {
            URL.revokeObjectURL(this.objectUrl);
            this.objectUrl = null;
        }
    }

    setBusy(busy) {
        this.imageTarget.closest('.tm-account__photo')?.classList.toggle('is-busy', busy);
        this.inputTarget.disabled = busy;
    }

    say(message, error = false) {
        this.statusTarget.textContent = message;
        this.statusTarget.classList.toggle('is-error', error);
    }
}
