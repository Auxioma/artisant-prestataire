/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';

/*
 * PR04 — éditeur de devis : brouillon enregistré automatiquement après une pause de saisie (aucun crédit consommé),
 * totaux, totaux de ligne et contrôle RG-120 recalculés par le serveur ; ajout (ligne, section), suppression et
 * réordonnancement des lignes. Sans JavaScript, « Enregistrer brouillon » soumet le formulaire. En révision (RG-102,
 * `revision` vrai), rien n'est enregistré : le serveur recalcule seulement les totaux et le contrôle RG-120.
 * Totaux affichés aussitôt à la frappe (total de ligne, HT, TVA par taux, TTC, acompte), avec les règles d'arrondi du
 * serveur (QuoteLine, QuoteTotals : arrondi à la ligne, remise globale répartie par taux, TVA arrondie par taux) ; la
 * réponse du serveur, après l'enregistrement, fait foi. Devis joint (mode « Joindre mon devis ») : totaux tirés des
 * montants HT saisis par taux.
 */
const AUTOSAVE_DELAY_MS = 1500;
const BP = 10000n;
const QTY_SCALE = 1000n;

export default class extends Controller {
    static targets = ['lines', 'row', 'template', 'lineTotal', 'ht', 'vat', 'ttc', 'mentions', 'blocked', 'certificate', 'status', 'error', 'send',
        'sumHt', 'sumRates', 'sumTtc', 'sumDiscountRow', 'sumDiscount', 'sumDepositRow', 'sumDeposit'];
    static values = { url: String, revision: Boolean, vatExempt: Boolean };

    connect() {
        this.recalculate();
    }

    disconnect() {
        window.clearTimeout(this.timer);
    }

    changed() {
        this.recalculate();
        window.clearTimeout(this.timer);
        this.timer = window.setTimeout(() => this.save(), AUTOSAVE_DELAY_MS);
    }

    addLine(event) {
        const next = this.rowTargets.reduce((max, row) => Math.max(max, this.index(row) + 1), 0);
        const fragment = this.templateTarget.content.cloneNode(true);
        fragment.querySelectorAll('[name], [id], [for]').forEach((el) => {
            for (const attr of ['name', 'id', 'for']) {
                if (el.hasAttribute(attr)) {
                    el.setAttribute(attr, el.getAttribute(attr).replaceAll('__i__', String(next)));
                }
            }
        });
        const row = fragment.querySelector('tr');
        row.querySelector('select[name$="[type]"]').value = event.currentTarget.dataset.type || 'labour';
        this.linesTarget.appendChild(fragment);
        this.applyType(row);
        row.querySelector('input[name$="[label]"]').focus();
    }

    remove(event) {
        event.currentTarget.closest('tr').remove();
        this.changed();
    }

    moveUp(event) {
        const row = event.currentTarget.closest('tr');
        if (row.previousElementSibling) {
            row.parentNode.insertBefore(row, row.previousElementSibling);
            this.changed();
        }
    }

    moveDown(event) {
        const row = event.currentTarget.closest('tr');
        if (row.nextElementSibling) {
            row.parentNode.insertBefore(row.nextElementSibling, row);
            this.changed();
        }
    }

    typeChanged(event) {
        this.applyType(event.currentTarget.closest('tr'));
    }

    applyType(row) {
        const type = row.querySelector('select[name$="[type]"]').value;
        const priced = type !== 'section' && type !== 'comment';
        row.classList.toggle('is-heading', !priced);
        row.querySelectorAll('input[name$="[quantity]"], input[name$="[unit]"], input[name$="[unit_price]"], input[name$="[discount]"], select[name$="[vat]"]').forEach((el) => {
            el.disabled = !priced;
        });
    }

    async save() {
        this.statusTarget.textContent = this.revisionValue ? 'Calcul…' : 'Enregistrement…';
        let response;
        try {
            const body = new FormData(this.element);
            body.delete('documents[]'); // le devis joint part par « Joindre », jamais avec l'enregistrement automatique
            response = await fetch(this.urlValue, { method: 'POST', body, headers: { Accept: 'application/json' } });
        } catch {
            this.statusTarget.textContent = this.revisionValue ? 'Calcul impossible (connexion) : réessai à la prochaine modification.' : 'Enregistrement impossible (connexion) : réessai à la prochaine modification.';
            return;
        }
        const data = await response.json().catch(() => ({}));
        if (!response.ok) {
            this.errorTarget.textContent = data.error || (this.revisionValue ? 'Les totaux n’ont pas pu être recalculés.' : 'Le brouillon n’a pas pu être enregistré.');
            this.errorTarget.hidden = false;
            this.statusTarget.textContent = '';
            return;
        }
        this.errorTarget.hidden = true;
        this.statusTarget.textContent = this.revisionValue ? 'Totaux à jour (non envoyé)' : (data.saved_at ? `Brouillon enregistré à ${data.saved_at}` : 'Brouillon enregistré');
        if (data.totals) {
            this.htTarget.textContent = data.totals.ht;
            this.vatTarget.textContent = data.totals.vat;
            this.ttcTarget.textContent = data.totals.ttc;
        }
        this.lineTotalTargets.forEach((cell, i) => {
            cell.textContent = data.lines?.[this.pricedIndex(i)] ?? '';
        });
        const sprite = (this.element.querySelector('use')?.getAttribute('href') || '').split('#')[0];
        this.mentionsTarget.replaceChildren(...(data.mentions || []).map((m) => {
            const li = document.createElement('li');
            li.className = m.ok ? 'is-ok' : 'is-missing';
            const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
            svg.setAttribute('class', 'tm-icon tm-icon--xs tm-icon--inherit');
            svg.setAttribute('aria-hidden', 'true');
            const use = document.createElementNS('http://www.w3.org/2000/svg', 'use');
            use.setAttribute('href', `${sprite}#${m.ok ? 'check' : 'alert'}`);
            svg.appendChild(use);
            li.append(svg, m.label);
            return li;
        }));
        this.blockedTarget.hidden = data.complete !== false;
        if (this.hasSendTarget) this.sendTarget.disabled = data.complete === false;
        this.certificateTarget.hidden = !data.certificate;
    }

    /* Totaux instantanés (centimes en BigInt : aucun dépassement de précision). Saisie invalide : ligne comptée à zéro. */
    recalculate() {
        if (!this.hasSumTtcTarget) return;
        const buckets = new Map();
        const documentMode = this.element.querySelector('input[name="mode"]:checked')?.value === 'document';
        // Devis joint : une ligne par montant HT saisi (QuoteForm::documentContent), sans remise ni acompte.
        this.element.querySelectorAll('input[name^="amounts["]').forEach((input) => {
            if (!documentMode || input.value.trim() === '') return;
            const rate = this.vatExemptValue ? 0n : BigInt(input.name.match(/\[(\d+)\]/)?.[1] ?? '0');
            buckets.set(rate, (buckets.get(rate) ?? 0n) + (this.decimal(input.value, 2) ?? 0n));
        });
        this.rowTargets.forEach((row, i) => {
            if (documentMode) return;
            const type = row.querySelector('select[name$="[type]"]')?.value;
            const cell = this.lineTotalTargets[i];
            if (type === 'section' || type === 'comment') {
                if (cell) cell.textContent = '';
                return;
            }
            const label = row.querySelector('input[name$="[label]"]').value.trim();
            const priceText = row.querySelector('input[name$="[unit_price]"]').value.trim();
            if (label === '' && priceText === '' && row.querySelector('input[name$="[quantity]"]').value.trim() === '') {
                if (cell) cell.textContent = '';
                return;
            }
            const qty = this.decimal(row.querySelector('input[name$="[quantity]"]').value || '1', 3);
            const price = this.decimal(priceText || '0', 2);
            const discount = this.percent(row.querySelector('input[name$="[discount]"]').value);
            const rate = this.vatExemptValue ? 0n : BigInt(row.querySelector('select[name$="[vat]"]')?.value || '0');
            const ht = qty === null || price === null || discount === null ? 0n : this.lineHt(qty, price, discount);
            if (cell) cell.textContent = this.money(ht);
            buckets.set(rate, (buckets.get(rate) ?? 0n) + ht);
        });
        const globalBp = documentMode ? 0n : (this.percent(this.element.querySelector('[name="global_discount"]')?.value) ?? 0n);
        let ht = 0n;
        let vat = 0n;
        let cut = 0n;
        const rates = [...buckets.entries()].sort((a, b) => (a[0] < b[0] ? 1 : -1)).map(([rate, base]) => {
            const lineCut = this.applyRate(base, globalBp);
            const net = base - lineCut;
            const tax = this.applyRate(net, rate);
            ht += net;
            vat += tax;
            cut += lineCut;
            return { rate, net, tax };
        });
        const ttc = ht + vat;
        this.sumHtTarget.textContent = this.money(ht);
        this.sumTtcTarget.textContent = this.money(ttc);
        this.sumDiscountRowTarget.hidden = cut === 0n;
        this.sumDiscountTarget.textContent = this.money(-cut);
        this.sumRatesTarget.replaceChildren(...(this.vatExemptValue ? [this.sumRow('TVA', 'Non applicable, art. 293 B du CGI')] : (rates.length ? rates : [{ rate: 0n, net: 0n, tax: 0n }]).map((r) => this.sumRow(`TVA ${this.rateLabel(r.rate)} sur ${this.money(r.net)}`, this.money(r.tax)))));
        const deposit = documentMode ? null : this.deposit(ttc);
        this.sumDepositRowTarget.hidden = deposit === null;
        if (deposit !== null) this.sumDepositTarget.textContent = deposit > ttc ? 'Supérieur au TTC' : this.money(deposit);
        this.htTarget.textContent = this.money(ht);
        this.vatTarget.textContent = this.vatExemptValue ? 'Non applicable' : this.money(vat);
        this.ttcTarget.textContent = this.money(ttc);
    }

    lineHt(qtyMilli, priceCents, discountBp) {
        const gross = (priceCents * qtyMilli + QTY_SCALE / 2n) / QTY_SCALE;
        return gross - this.applyRate(gross, discountBp);
    }

    /* Money::applyRate : arrondi au centime le plus proche (moitié vers le haut, symétrique). */
    applyRate(amount, bp) {
        const product = amount * bp;
        return product >= 0n ? (product + BP / 2n) / BP : -((-product + BP / 2n) / BP);
    }

    deposit(ttc) {
        const type = this.element.querySelector('[name="deposit_type"]')?.value;
        const value = this.element.querySelector('[name="deposit_value"]')?.value ?? '';
        if (!type || value.trim() === '') return null;
        if (type === 'percent') {
            const bp = this.percent(value);
            return bp === null ? null : this.applyRate(ttc, bp);
        }
        return this.decimal(value, 2);
    }

    /* QuoteForm::decimal : « 1 150,50 » → 115050 (2 décimales) ; invalide → null. */
    decimal(text, decimals) {
        const normalized = String(text).replace(/[\s\u00a0\u202f]/g, '').replace(',', '.');
        if (!new RegExp(`^\\d{1,9}(\\.\\d{1,${decimals}})?$`).test(normalized)) return null;
        const [int, frac = ''] = normalized.split('.');
        return BigInt(int) * 10n ** BigInt(decimals) + BigInt(frac.padEnd(decimals, '0') || '0');
    }

    percent(text) {
        if (text === undefined || String(text).trim() === '') return 0n;
        const bp = this.decimal(String(text).replace('%', '').trim(), 2);
        return bp === null || bp > BP ? null : bp;
    }

    /* FrenchNumber::money : « 1 234,56 € » (espace fine insécable, espace insécable avant €). */
    money(cents) {
        const negative = cents < 0n;
        const abs = negative ? -cents : cents;
        const euros = (abs / 100n).toString().replace(/\B(?=(\d{3})+(?!\d))/g, '\u202f');
        return `${negative ? '−' : ''}${euros},${(abs % 100n).toString().padStart(2, '0')}\u00a0€`;
    }

    rateLabel(bp) {
        const text = (Number(bp) / 100).toFixed(2).replace('.', ',').replace(/0+$/, '').replace(/,$/, '');
        return `${text} %`;
    }

    sumRow(label, value) {
        const row = document.createElement('div');
        const dt = document.createElement('dt');
        const dd = document.createElement('dd');
        dt.textContent = label;
        dd.textContent = value;
        row.append(dt, dd);
        return row;
    }

    /* Les lignes entièrement vides ne sont pas enregistrées : correspondance des totaux par position parmi les lignes remplies. */
    pricedIndex(i) {
        let position = -1;
        for (let k = 0; k <= i; k++) {
            const row = this.rowTargets[k];
            const label = row.querySelector('input[name$="[label]"]').value.trim();
            const price = row.querySelector('input[name$="[unit_price]"]')?.value.trim() ?? '';
            if (label !== '' || price !== '') {
                position++;
            }
        }
        return position;
    }

    index(row) {
        const match = row.querySelector('[name^="lines["]')?.getAttribute('name').match(/^lines\[(\d+)\]/);
        return match ? Number(match[1]) : 0;
    }
}
