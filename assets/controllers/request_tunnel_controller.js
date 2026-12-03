/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';

/*
 * P11 — tunnel de dépôt de demande : sauvegarde automatique du brouillon toutes les 10 s quand la saisie a changé
 * (P11.1, RG-060), catégorie → prestations (étape 1), questions conditionnelles (étape 2), envoi des photos avec
 * progression (étape 3), ville et adresse suggérées (étape 4). Sans JavaScript, le tunnel reste utilisable : chaque
 * étape est enregistrée à l'envoi du formulaire.
 */
const AUTOSAVE_MS = 10000;
/* Étape 3 : suivi de l'analyse antivirus (toutes les 2,5 s, au plus 2 min ; au-delà, la photo sera jointe plus tard). */
const SCAN_POLL_MS = 2500;
const SCAN_POLL_MAX = 48;
/* Aperçu local (avant la fin de l'envoi) : petite image « data: », seule source locale permise par la CSP du site. */
const PREVIEW_SIDE = 480;
/* Messages selon le statut HTTP quand la réponse n'en donne pas. */
const UPLOAD_STATUS_MESSAGES = {
    0: 'connexion interrompue, réessayez',
    403: 'la page a expiré, rechargez-la puis réessayez',
    413: 'fichier trop lourd',
    429: 'trop de fichiers envoyés depuis votre connexion, réessayez dans une heure',
};
const STATE_LABELS = {
    quarantined: 'Analyse de sécurité…',
    available: 'Ajoutée',
    rejected: 'Refusée (fichier non conforme)',
};

export default class extends Controller {
    static targets = ['form', 'status', 'category', 'jobSelect', 'question', 'address', 'addressList', 'addressInsee', 'addressPostal', 'dateField',
        'upload', 'uploadSubmit', 'uploadErrors', 'uploadFull', 'files', 'tileTemplate', 'replaceInput', 'city', 'cityInsee', 'cityList'];
    static values = { url: String, step: Number };

    connect() {
        this.dirty = false;
        this.timer = window.setInterval(() => this.save(), AUTOSAVE_MS);
        this.refreshQuestions();
        this.filterJobs();
        if (this.hasUploadSubmitTarget) {
            this.uploadSubmitTarget.hidden = true; // envoi immédiat avec progression
        }
        if (this.hasFilesTarget) {
            this.queue = Promise.resolve();
            this.filesTarget.querySelectorAll('[data-role=replace]').forEach((button) => { button.hidden = false; });
            this.pollScan();
        }
    }

    disconnect() {
        window.clearInterval(this.timer);
        window.clearTimeout(this.scanTimer);
    }

    changed() {
        this.dirty = true;
        this.refreshQuestions();
        this.refreshDate();
    }

    /* Étape 4 : le champ date n'est affiché que pour « Date précise ». */
    refreshDate() {
        if (!this.hasDateFieldTarget || !this.hasFormTarget) {
            return;
        }
        const timing = this.formTarget.querySelector('input[name="timing"]:checked');
        this.dateFieldTarget.hidden = !timing || timing.value !== 'date';
    }

    /* Étape 4 : suggestions d'adresses (BAN via /api/adresses, dans la ville choisie), au clavier comme à la souris. */
    suggestAddress(event) {
        const input = event.target;
        this.addressInseeTarget.value = '';
        this.addressPostalTarget.value = '';
        window.clearTimeout(this.addressTimer);
        const query = input.value.trim();
        if (query.length < 3) {
            this.closeList(input, this.addressListTarget);
            return;
        }
        this.addressTimer = window.setTimeout(async () => {
            try {
                const insee = this.hasCityInseeTarget ? this.cityInseeTarget.value : '';
                const url = `${this.addressTarget.dataset.url}?q=${encodeURIComponent(query)}${insee ? `&insee=${encodeURIComponent(insee)}` : ''}`;
                const response = await fetch(url, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
                const data = response.ok ? await response.json() : { items: [] };
                this.renderList(input, this.addressListTarget, data.items || [], (item) => {
                    input.value = item.label;
                    this.addressInseeTarget.value = item.insee;
                    this.addressPostalTarget.value = item.postal_code;
                    this.dirty = true;
                });
            } catch {
                this.closeList(input, this.addressListTarget);
            }
        }, 250);
    }

    /* Liste de suggestions en combobox ARIA (flèches, Entrée, Échap). */
    renderList(input, list, items, choose) {
        list.replaceChildren();
        items.forEach((item, index) => {
            const option = document.createElement('li');
            option.id = `${list.id}_${index}`;
            option.setAttribute('role', 'option');
            option.setAttribute('aria-selected', 'false');
            option.textContent = item.label;
            option.addEventListener('mousedown', (e) => {
                e.preventDefault();
                choose(item);
                this.closeList(input, list);
            });
            list.append(option);
        });
        list.hidden = items.length === 0;
        input.setAttribute('aria-expanded', String(items.length > 0));
        list.choose = (index) => {
            choose(items[index]);
            this.closeList(input, list);
        };
        list.activeIndex = -1;
    }

    keyboard(event, list) {
        const options = Array.from(list.querySelectorAll('[role="option"]'));
        if (list.hidden || options.length === 0) {
            return;
        }
        if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            event.preventDefault();
            const step = event.key === 'ArrowDown' ? 1 : -1;
            list.activeIndex = (list.activeIndex + step + options.length) % options.length;
            options.forEach((o, i) => o.setAttribute('aria-selected', String(i === list.activeIndex)));
            event.target.setAttribute('aria-activedescendant', options[list.activeIndex].id);
        } else if (event.key === 'Enter' && list.activeIndex >= 0) {
            event.preventDefault();
            list.choose(list.activeIndex);
        } else if (event.key === 'Escape') {
            this.closeList(event.target, list);
        }
    }

    addressKey(event) {
        this.keyboard(event, this.addressListTarget);
    }

    cityKey(event) {
        this.keyboard(event, this.cityListTarget);
    }

    closeList(input, list) {
        list.hidden = true;
        input.setAttribute('aria-expanded', 'false');
        input.removeAttribute('aria-activedescendant');
    }

    async save() {
        if (!this.dirty || !this.hasFormTarget) {
            return;
        }
        this.dirty = false;
        const data = new FormData(this.formTarget);
        data.set('step', String(this.stepValue));
        data.delete('action');
        try {
            const response = await fetch(this.urlValue, { method: 'POST', body: data, credentials: 'same-origin', headers: { Accept: 'application/json' } });
            if (response.ok) {
                this.announce(`Brouillon enregistré à ${new Date().toLocaleTimeString('fr-FR', { hour: '2-digit', minute: '2-digit' })}.`);
            } else {
                this.dirty = true;
            }
        } catch {
            this.dirty = true;
            this.announce('Enregistrement automatique impossible pour le moment : votre saisie sera enregistrée à l’étape suivante.');
        }
    }

    /* Étape 5 (Figma 5:162) : « afficher / masquer » le mot de passe. */
    togglePassword(event) {
        const input = this.element.querySelector('#password');
        if (!input) {
            return;
        }
        const visible = input.type === 'password';
        input.type = visible ? 'text' : 'password';
        event.currentTarget.setAttribute('aria-pressed', String(visible));
    }

    /* Étape 1 (Figma 5:2) : la carte de catégorie choisie restreint la liste « Type de prestation ». */
    filterJobs() {
        if (!this.hasJobSelectTarget) {
            return;
        }
        const chosen = this.categoryTargets.map((card) => card.querySelector('input')).find((input) => input.checked);
        Array.from(this.jobSelectTarget.querySelectorAll('optgroup')).forEach((group) => {
            const visible = !chosen || group.label === chosen.value;
            group.hidden = !visible;
            group.disabled = !visible;
        });
        const selected = this.jobSelectTarget.selectedOptions[0];
        if (selected && selected.parentElement.disabled) {
            this.jobSelectTarget.value = '';
        }
    }

    /*
     * Étape 3 (Figma 99:2230) : chaque fichier choisi apparaît aussitôt (aperçu local), puis part à son tour avec sa
     * progression ; la réponse du serveur le rattache au brouillon (retrait, remplacement, analyse suivie) sans
     * rechargement de la page.
     */
    filesChosen(event) {
        const files = Array.from(event.target.files || []);
        event.target.value = '';
        this.enqueue(files);
    }

    dragOver(event) {
        event.preventDefault();
        this.uploadTarget.classList.add('tm-dropzone--over');
    }

    dragLeave() {
        this.uploadTarget.classList.remove('tm-dropzone--over');
    }

    drop(event) {
        event.preventDefault();
        this.dragLeave();
        this.enqueue(Array.from(event.dataTransfer?.files || []));
    }

    enqueue(files) {
        if (files.length === 0) {
            return;
        }
        this.showUploadErrors([]);
        this.uploadsHalted = false;
        const errors = [];
        for (const file of files) {
            const error = this.precheck(file, this.tiles().length);
            if (error) {
                errors.push(error);
                continue;
            }
            const tile = this.newTile(file);
            this.filesTarget.append(tile);
            this.queue = this.queue.then(() => this.uploadInto(tile, file));
        }
        this.showUploadErrors(errors);
        this.refreshCapacity();
        this.queue = this.queue.then(() => this.pollScan());
    }

    /* Contrôles faits avant l'envoi : rien ne part pour un fichier que le serveur refuserait. */
    precheck(file, count) {
        const { maxBytes, maxMb, maxFiles } = this.uploadTarget.dataset;
        if (count >= Number(maxFiles)) {
            return `« ${file.name} » : ${maxFiles} fichiers au maximum par demande.`;
        }
        if (file.size > Number(maxBytes)) {
            return `« ${file.name} » : fichier trop lourd (${maxMb} Mo maximum).`;
        }

        return null;
    }

    tiles() {
        return Array.from(this.filesTarget.querySelectorAll('.tm-request-file'));
    }

    newTile(file) {
        const tile = this.tileTemplateTarget.content.firstElementChild.cloneNode(true);
        tile.querySelector('[data-role=name]').textContent = file.name;
        tile.querySelector('[data-role=name]').title = file.name;
        if (file.type.startsWith('image/')) {
            this.localPreview(tile, file);
        }
        this.setState(tile, 'uploading', 'En attente…');

        return tile;
    }

    /* Aperçu immédiat, réduit dans le navigateur ; sans effet si l'image ne peut pas être décodée (l'icône reste). */
    async localPreview(tile, file) {
        try {
            const bitmap = await createImageBitmap(file);
            const ratio = Math.min(1, PREVIEW_SIDE / Math.max(bitmap.width, bitmap.height));
            const canvas = document.createElement('canvas');
            canvas.width = Math.max(1, Math.round(bitmap.width * ratio));
            canvas.height = Math.max(1, Math.round(bitmap.height * ratio));
            canvas.getContext('2d').drawImage(bitmap, 0, 0, canvas.width, canvas.height);
            bitmap.close();
            const image = tile.querySelector('[data-role=image]');
            if (image.getAttribute('src')) {
                return; // vignette du serveur déjà affichée
            }
            image.src = canvas.toDataURL('image/jpeg', 0.8);
            image.alt = `Photo ajoutée : ${file.name}`;
            image.hidden = false;
            tile.querySelector('[data-role=icon]').hidden = true;
        } catch {
            // format non décodable par le navigateur : l'icône reste affichée
        }
    }

    /* Envoie un fichier dans sa vignette (`replaces` : fichier remplacé) ; résout par true si le fichier est enregistré. */
    uploadInto(tile, file, replaces = null) {
        if (this.uploadsHalted) {
            // Le serveur vient de signaler une panne : les fichiers suivants ne partent pas (un seul message affiché).
            this.discardTile(tile);

            return Promise.resolve(false);
        }
        const progress = tile.querySelector('[data-role=progress]');
        progress.hidden = false;
        this.setState(tile, 'uploading', 'Envoi 0 %');

        return new Promise((resolve) => {
            const data = new FormData();
            data.append('_token', this.uploadTarget.querySelector('input[name="_token"]').value);
            data.append('files[]', file, file.name);
            if (replaces) {
                data.append('replaces', replaces);
            }
            const xhr = new XMLHttpRequest();
            xhr.open('POST', this.uploadTarget.action);
            xhr.setRequestHeader('Accept', 'application/json');
            xhr.upload.addEventListener('progress', (e) => {
                if (e.lengthComputable) {
                    const pct = Math.round((e.loaded / e.total) * 100);
                    progress.value = pct;
                    this.setState(tile, 'uploading', pct < 100 ? `Envoi ${pct} %` : 'Traitement…');
                }
            });
            xhr.upload.addEventListener('load', () => this.setState(tile, 'uploading', 'Traitement…'));
            xhr.addEventListener('loadend', () => {
                progress.hidden = true;
                const body = this.json(xhr.responseText);
                const stored = Array.isArray(body?.files) ? body.files[0] : null;
                if (stored) {
                    this.attachTile(tile, stored);
                } else {
                    this.discardTile(tile);
                    const failure = xhr.status >= 500 ? `l’envoi de fichiers est momentanément indisponible (erreur ${xhr.status}, notre équipe est prévenue). Vous pouvez continuer votre demande sans photo` : (UPLOAD_STATUS_MESSAGES[xhr.status] ?? 'envoi impossible pour le moment, réessayez');
                    const errors = Array.isArray(body?.errors) && body.errors.length > 0 ? body.errors : [`« ${file.name} » : ${failure}.`];
                    this.uploadsHalted = xhr.status >= 500;
                    this.showUploadErrors([...this.currentErrors(), ...errors]);
                }
                resolve(Boolean(stored));
            });
            xhr.send(data);
        });
    }

    /* Vignette rattachée au fichier enregistré : lien vers la photo entière, retrait et remplacement. */
    attachTile(tile, stored) {
        tile.dataset.fileId = stored.id;
        tile.querySelector('[data-role=preview]').dataset.view = stored.view;
        tile.querySelector('[data-role=remove]').action = stored.delete;
        tile.querySelector('[data-role=actions]').hidden = false;
        tile.querySelector('[data-role=replace]').hidden = false;
        tile.querySelectorAll('[aria-label^="Retirer"], [aria-label^="Remplacer"]').forEach((button) => {
            button.setAttribute('aria-label', `${button.getAttribute('aria-label').split(' ')[0]} ${stored.name}`);
        });
        this.applyStatus(tile, stored);
    }

    applyStatus(tile, stored) {
        this.setState(tile, stored.status, STATE_LABELS[stored.status] ?? '');
        const preview = tile.querySelector('[data-role=preview]');
        const available = stored.status === 'available';
        preview.toggleAttribute('aria-disabled', !available);
        // Pas de lien avant la fin de l'analyse : la photo n'est servie qu'une fois déclarée saine (sinon 404).
        if (available && preview.dataset.view) {
            preview.href = preview.dataset.view;
        } else {
            preview.removeAttribute('href');
        }
        const image = tile.querySelector('[data-role=image]');
        if (available && stored.image && !image.getAttribute('src')) {
            image.src = stored.thumbnail;
            image.alt = `Photo ajoutée : ${stored.name} (ouvrir en grand)`;
            image.hidden = false;
            tile.querySelector('[data-role=icon]').hidden = true;
        }
    }

    setState(tile, status, label) {
        tile.dataset.status = status;
        const state = tile.querySelector('[data-role=state]');
        state.textContent = label;
        state.classList.toggle('tm-request-file__state--pending', status === 'uploading' || status === 'quarantined');
        state.classList.toggle('tm-request-file__state--refused', status === 'rejected');
    }

    discardTile(tile) {
        tile.remove();
        this.refreshCapacity();
    }

    refreshCapacity() {
        const full = this.tiles().length >= Number(this.uploadTarget.dataset.maxFiles);
        this.uploadTarget.hidden = full;
        if (this.hasUploadFullTarget) {
            this.uploadFullTarget.hidden = !full;
        }
    }

    /* Suit l'analyse antivirus des fichiers en attente, sans recharger la page. */
    pollScan(attempt = 0) {
        window.clearTimeout(this.scanTimer);
        const pending = () => this.tiles().filter((tile) => tile.dataset.status === 'quarantined');
        if (pending().length === 0) {
            return;
        }
        if (attempt >= SCAN_POLL_MAX) {
            pending().forEach((tile) => this.setState(tile, 'quarantined', 'Analyse en cours : vous pouvez continuer, la photo sera jointe.'));

            return;
        }
        this.scanTimer = window.setTimeout(async () => {
            try {
                const response = await fetch(this.uploadTarget.dataset.statusUrl, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
                const body = response.ok ? await response.json() : null;
                for (const stored of body?.files ?? []) {
                    const tile = this.filesTarget.querySelector(`.tm-request-file[data-file-id="${stored.id}"]`);
                    if (tile && tile.dataset.status === 'quarantined' && stored.status !== 'quarantined') {
                        this.applyStatus(tile, stored);
                    }
                }
            } catch {
                // réseau momentanément indisponible : nouvel essai au tour suivant
            }
            this.pollScan(attempt + 1);
        }, SCAN_POLL_MS);
    }

    /* « Retirer » : sans rechargement ; sans JavaScript, le formulaire est envoyé normalement. */
    async removeFile(event) {
        event.preventDefault();
        const tile = event.target.closest('.tm-request-file');
        this.showUploadErrors([]);
        const error = await this.deleteStored(tile);
        if (error) {
            this.showUploadErrors([error]);
        }
    }

    async deleteStored(tile) {
        const form = tile.querySelector('[data-role=remove]');
        tile.classList.add('is-busy');
        try {
            const response = await fetch(form.action, { method: 'POST', body: new FormData(form), headers: { Accept: 'application/json' }, credentials: 'same-origin' });
            const body = this.json(await response.text());
            if (!body?.removed) {
                tile.classList.remove('is-busy');

                return body?.error ?? `« ${tile.querySelector('[data-role=name]').textContent} » : retrait impossible pour le moment, réessayez.`;
            }
        } catch {
            tile.classList.remove('is-busy');

            return 'Connexion interrompue : le fichier n’a pas été retiré, réessayez.';
        }
        this.discardTile(tile);

        return null;
    }

    /* « Remplacer » : un nouveau fichier prend la place de celui de la vignette. */
    replaceFile(event) {
        this.replacing = event.target.closest('.tm-request-file');
        this.replaceInputTarget.click();
    }

    async replaceChosen(event) {
        const file = event.target.files?.[0];
        event.target.value = '';
        const old = this.replacing;
        this.replacing = null;
        if (!file || !old?.dataset.fileId) {
            return;
        }
        this.showUploadErrors([]);
        // Le nouveau fichier prend la place de l'ancien : contrôlé comme s'il n'y avait pas un fichier de plus.
        const error = this.precheck(file, this.tiles().length - 1);
        if (error) {
            this.showUploadErrors([error]);

            return;
        }
        const tile = this.newTile(file);
        old.before(tile);
        old.classList.add('is-busy');
        this.queue = this.queue.then(async () => {
            if (await this.uploadInto(tile, file, old.dataset.fileId)) {
                old.remove(); // retiré et détruit par le serveur
            } else {
                old.classList.remove('is-busy');
            }
            this.refreshCapacity();
            this.pollScan();
        });
    }

    showUploadErrors(errors) {
        if (!this.hasUploadErrorsTarget) {
            return;
        }
        const list = this.uploadErrorsTarget.querySelector('ul');
        list.replaceChildren(...errors.map((message) => {
            const item = document.createElement('li');
            item.textContent = message;

            return item;
        }));
        this.uploadErrorsTarget.hidden = errors.length === 0;
    }

    currentErrors() {
        return this.hasUploadErrorsTarget ? Array.from(this.uploadErrorsTarget.querySelectorAll('li'), (item) => item.textContent) : [];
    }

    json(text) {
        try {
            return JSON.parse(text);
        } catch {
            return null;
        }
    }

    /* Étape 4 : date au format français jj/mm/aaaa, barres obliques ajoutées pendant la saisie. */
    maskDate(event) {
        const input = event.target;
        if (event.inputType && event.inputType.startsWith('delete')) {
            return;
        }
        const digits = input.value.replace(/\D/g, '').slice(0, 8);
        const parts = [digits.slice(0, 2), digits.slice(2, 4), digits.slice(4)].filter((part) => part !== '');
        input.value = parts.join('/') + ((digits.length === 2 || digits.length === 4) ? '/' : '');
    }

    /* Étape 4 (Figma 5:110) : « Ville ou code postal » (référentiel des communes), qui restreint ensuite l'adresse. */
    suggestCity(event) {
        const input = event.target;
        this.cityInseeTarget.value = '';
        window.clearTimeout(this.cityTimer);
        const query = input.value.trim();
        if (query.length < 2) {
            this.closeList(input, this.cityListTarget);
            return;
        }
        this.cityTimer = window.setTimeout(async () => {
            try {
                const response = await fetch(`${input.dataset.url}?type=lieu&q=${encodeURIComponent(query)}`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
                const data = response.ok ? await response.json() : { lieux: [] };
                const items = (data.lieux || []).map((p) => ({ label: `${p.nom} (${p.codesPostaux[0] || ''})`, insee: p.insee, postal: p.codesPostaux[0] || '' }));
                this.renderList(input, this.cityListTarget, items, (item) => {
                    input.value = item.label;
                    this.cityInseeTarget.value = item.insee;
                    this.dirty = true;
                });
            } catch {
                this.closeList(input, this.cityListTarget);
            }
        }, 200);
    }

    /* Une question conditionnelle n'est affichée que si la réponse à la question dont elle dépend correspond. */
    refreshQuestions() {
        if (!this.hasFormTarget) {
            return;
        }
        this.questionTargets.forEach((question) => {
            const field = question.dataset.showIfField;
            if (!field) {
                return;
            }
            const expected = (question.dataset.showIfValues || '').split(' ');
            const given = Array.from(this.formTarget.querySelectorAll(`[name="answers[${field}]"], [name="answers[${field}][]"]`))
                .filter((input) => (input.type === 'radio' || input.type === 'checkbox' ? input.checked : input.value !== ''))
                .map((input) => input.value);
            question.hidden = !given.some((value) => expected.includes(value));
        });
    }

    announce(message) {
        if (this.hasStatusTarget) {
            this.statusTarget.textContent = message;
        }
    }

}
