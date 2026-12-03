/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';

/*
 * Devis joint (éditeur de devis) : au choix des fichiers, les photos sont réduites dans le navigateur (2400 px, JPEG,
 * lisibles à l'impression et légères quelles que soient les limites du serveur), puis le formulaire part vers
 * « Joindre » avec la saisie en cours. Suivi de l'analyse antivirus des fichiers déjà joints, sans recharger la page.
 * Sans JavaScript : bouton « Joindre » classique.
 */
const MAX_SIDE = 2400;
const QUALITY = 0.85;
const TYPES = ['application/pdf', 'image/jpeg', 'image/png', 'image/webp'];
const POLL_MS = 2500;
const POLL_MAX = 48;
const LABELS = { available: 'Prêt', quarantined: 'Analyse antivirus…', rejected: 'Refusé : retirez-le' };

export default class extends Controller {
    static targets = ['input', 'submit', 'status', 'state'];
    static values = { stateUrl: String, pending: Boolean };

    connect() {
        this.element.dataset.quoteDocumentReady = '';
        if (this.pendingValue) {
            this.poll();
        }
    }

    disconnect() {
        clearTimeout(this.timer);
    }

    async choose() {
        const files = [...(this.inputTarget.files ?? [])];
        if (files.length === 0) {
            return;
        }
        const refused = files.filter((file) => !TYPES.includes(file.type));
        if (refused.length > 0) {
            this.say(`Format non accepté (${refused.map((f) => f.name).join(', ')}) : PDF, JPG, PNG ou WebP. Une photo ou une capture de votre devis convient.`);
            this.inputTarget.value = '';
            return;
        }
        this.element.classList.add('is-busy');
        this.say(files.length > 1 ? `Envoi de ${files.length} fichiers…` : 'Envoi du devis…');
        const ready = await Promise.all(files.map((file) => this.shrink(file)));
        try {
            const transfer = new DataTransfer();
            ready.forEach((file) => transfer.items.add(file));
            this.inputTarget.files = transfer.files;
        } catch {
            // navigateur ancien : les fichiers d'origine partent tels quels
        }
        this.inputTarget.closest('form').requestSubmit(this.submitTarget);
    }

    /** Photo réduite (appareils récents : 3 à 8 Mo) ; PDF, petite image ou échec : fichier d'origine. */
    async shrink(file) {
        if (!file.type.startsWith('image/')) {
            return file;
        }
        try {
            const bitmap = await createImageBitmap(file, { imageOrientation: 'from-image' });
            const ratio = Math.min(1, MAX_SIDE / Math.max(bitmap.width, bitmap.height));
            if (ratio === 1 && file.size < 1.5 * 1024 * 1024) {
                bitmap.close();
                return file;
            }
            const canvas = document.createElement('canvas');
            canvas.width = Math.round(bitmap.width * ratio);
            canvas.height = Math.round(bitmap.height * ratio);
            const context = canvas.getContext('2d');
            context.fillStyle = '#fff'; // PNG transparent : fond blanc, comme sur le papier
            context.fillRect(0, 0, canvas.width, canvas.height);
            context.drawImage(bitmap, 0, 0, canvas.width, canvas.height);
            bitmap.close();
            const blob = await new Promise((resolve) => canvas.toBlob(resolve, 'image/jpeg', QUALITY));

            return blob ? new File([blob], file.name.replace(/\.[^.]+$/, '') + '.jpg', { type: 'image/jpeg' }) : file;
        } catch {
            return file;
        }
    }

    poll(attempt = 0) {
        this.timer = setTimeout(async () => {
            let pending = true;
            try {
                const response = await fetch(this.stateUrlValue, { headers: { Accept: 'application/json' }, cache: 'no-store', credentials: 'same-origin' });
                const data = await response.json();
                (data.files ?? []).forEach(({ id, status }) => {
                    const item = this.element.querySelector(`[data-file-id="${id}"]`);
                    if (item) {
                        item.dataset.status = status;
                        item.querySelector('[data-quote-document-target="state"]').textContent = LABELS[status] ?? '';
                    }
                });
                pending = data.pending;
            } catch {
                // réseau momentané : nouvel essai au prochain tour
            }
            if (pending && attempt + 1 < POLL_MAX) {
                this.poll(attempt + 1);
            }
        }, POLL_MS);
    }

    say(message) {
        if (this.hasStatusTarget) {
            this.statusTarget.textContent = message;
        }
    }
}
