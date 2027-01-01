<?php
/**
 * GABARIT — copie ce fichier HORS de public_html sur le serveur, par
 * exemple à ~/lgf-config.php (un dossier au-dessus de public_html),
 * remplis les vraies valeurs, puis ne le commite JAMAIS dans Git.
 *
 * traiter-commande.php va chercher ce fichier à dirname(__DIR__, 2) .
 * "/lgf-config.php" — c'est-à-dire un niveau au-dessus de public_html,
 * donc jamais accessible par une URL.
 */

return [
    // URL de l'application Web Google Apps Script (se termine par /exec),
    // obtenue après le déploiement du script commandes-sheet.gs.
    "sheet_webhook_url" => "https://script.google.com/macros/s/XXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXX/exec",

    // Même jeton secret que celui collé dans la variable JETON_ATTENDU
    // du script Apps Script. Génère-le par exemple avec :
    //   openssl rand -hex 32
    "sheet_token" => "colle-ici-un-jeton-secret-long-et-aleatoire",

    // Mot de passe pour confirmer-paiement.php (l'outil qui envoie le
    // courriel de confirmation de paiement). Choisis-en un que toi seul
    // connais — pas besoin d'un format particulier.
    "admin_password" => "change-moi",
];
