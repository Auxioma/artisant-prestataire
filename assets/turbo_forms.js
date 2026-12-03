/*
 * Formulaires envoyés par le navigateur, pas par Turbo (mode « optin » : seul un formulaire marqué
 * data-turbo="true" passerait par Turbo ; aucun ne l'est). Turbo 8 ignore la réponse d'un envoi qui redirige vers la
 * même page avec une ancre (« /admin/forfaits#rapprochement ») : il croit à un simple saut d'ancre, ne rafraîchit pas
 * la page et le message de confirmation est perdu (bouton en attente, actualisation nécessaire). Une redirection vers
 * une autre origine ou un autre schéma est aussi refusée à une requête JavaScript. Les liens restent servis par Turbo.
 */
import { config } from '@hotwired/turbo';

config.forms.mode = 'optin';
