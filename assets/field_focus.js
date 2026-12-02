/*
 * Un clic n'importe où dans le cadre d'un champ (icône, libellé décoratif, marges, chevron) place le curseur dans la
 * saisie du premier coup : la zone de saisie ne couvre qu'un tiers à la moitié du cadre visible. Les éléments
 * interactifs du cadre (bouton « Utiliser ma position », suggestions, liens) gardent leur propre comportement.
 */
const FRAMES = '.tm-field__control, .tm-field--inset, .tm-home-search__field, .tm-search__field, .tm-error-page__search, .tm-footer__email, .tm-offers__place, .tm-pro-search, .tm-qedit__box';
const INTERACTIVE = 'input, textarea, select, button, a, label, summary, [role="listbox"], [role="option"], [contenteditable]';

document.addEventListener('mousedown', (event) => {
    if (0 !== event.button || !(event.target instanceof Element)) {
        return;
    }
    const frame = event.target.closest(FRAMES);
    if (!frame || event.target.closest(INTERACTIVE)) {
        return;
    }
    const field = frame.querySelector('input:not([type="hidden"], [type="checkbox"], [type="radio"], [disabled]), textarea:not([disabled]), select:not([disabled])');
    if (!field) {
        return;
    }
    event.preventDefault(); // garde le focus sur le champ (sinon le clic le rendrait au conteneur)
    field.focus();
    // Types qui acceptent un curseur programmé (pas « email » ni « number », qui lèveraient une erreur).
    if ('function' === typeof field.setSelectionRange && /^(text|search|tel|url|password)$/.test(field.type)) {
        const end = field.value.length;
        field.setSelectionRange(end, end); // curseur en fin de texte, rien n'est sélectionné
    }
});
