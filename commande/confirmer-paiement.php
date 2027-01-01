<?php
declare(strict_types=1);

/**
 * Outil interne (protégé par mot de passe) : envoie le courriel de
 * confirmation de paiement à un client une fois son virement Interac reçu.
 *
 * Utilisation : ouvrir cette page dans un navigateur, entrer le mot de passe
 * admin et le numéro de commande (ex. GF-0005). Si la commande a été passée
 * après la mise en place de ce système, le nom et le courriel du client sont
 * retrouvés automatiquement ; sinon (commandes plus anciennes), les saisir
 * à la main.
 */

require __DIR__ . "/fonctions-communes.php";

$siteName = "Le Goûter Français";
$noReplyFrom = "no-reply@legouterfrancais.com";
$toOwner = "contact@legouterfrancais.com";
$siteUrl = "https://legouterfrancais.com";
$adressePickup = "225 rue des Pins Est, Québec, G1L 1T1";
$dossierCommandes = __DIR__ . "/data/commandes";
$erreursLog = __DIR__ . "/data/erreurs.log";

$configSecretPath = dirname(__DIR__, 2) . "/lgf-config.php";
$configSecret = is_file($configSecretPath) ? (include $configSecretPath) : [];
$motDePasseAttendu = is_array($configSecret) ? (string)($configSecret["admin_password"] ?? "") : "";

function trouverCommande(string $dossier, string $numero): ?array {
    $numero = preg_replace('/[^A-Za-z0-9\-]/', '', $numero);
    $chemin = $dossier . "/" . $numero . ".json";
    if (!is_file($chemin)) {
        return null;
    }
    $contenu = file_get_contents($chemin);
    $donnees = $contenu !== false ? json_decode($contenu, true) : null;
    return is_array($donnees) ? $donnees : null;
}

function enregistrerCommande(string $dossier, string $numero, array $donnees): void {
    if (!is_dir($dossier)) {
        @mkdir($dossier, 0755, true);
    }
    $numero = preg_replace('/[^A-Za-z0-9\-]/', '', $numero);
    @file_put_contents(
        $dossier . "/" . $numero . ".json",
        json_encode($donnees, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)
    );
}

function page(string $titre, string $contenu): void {
    header("Content-Type: text/html; charset=UTF-8");
    echo "<!DOCTYPE html><html lang=\"fr-CA\"><head><meta charset=\"UTF-8\">"
        . "<meta name=\"viewport\" content=\"width=device-width, initial-scale=1\">"
        . "<meta name=\"robots\" content=\"noindex, nofollow\">"
        . "<title>" . e($titre) . "</title>"
        . "<style>
            body{font-family:Arial,Helvetica,sans-serif;background:#F7F1E6;color:#1F3329;margin:0;padding:40px 20px;}
            .box{max-width:420px;margin:0 auto;background:#FFFFFF;border-radius:16px;padding:32px;box-shadow:0 4px 20px rgba(31,51,41,0.08);}
            h1{font-size:19px;margin:0 0 20px;}
            label{display:block;font-size:13.5px;font-weight:bold;margin:14px 0 6px;}
            input{width:100%;padding:10px 12px;border-radius:8px;border:1.5px solid rgba(31,51,41,0.2);font-size:14px;box-sizing:border-box;}
            button{width:100%;margin-top:20px;padding:12px;border:none;border-radius:999px;background:#1F3329;color:#fff;font-weight:bold;font-size:14.5px;cursor:pointer;}
            .msg{padding:12px 14px;border-radius:8px;font-size:13.5px;margin-bottom:16px;}
            .msg.ok{background:rgba(127,95,38,0.12);color:#7F5F26;}
            .msg.err{background:rgba(194,71,59,0.12);color:#C2473B;}
            a{color:#7F5F26;}
          </style></head><body><div class=\"box\">"
        . $contenu
        . "</div></body></html>";
}

$methode = $_SERVER["REQUEST_METHOD"] ?? "GET";

if ($methode !== "POST") {
    page("Confirmer un paiement", "
        <h1>Confirmer un paiement</h1>
        <form method=\"POST\">
          <label for=\"mdp\">Mot de passe</label>
          <input type=\"password\" id=\"mdp\" name=\"mot_de_passe\" required autofocus>
          <label for=\"numero\">Numéro de commande</label>
          <input type=\"text\" id=\"numero\" name=\"numero\" placeholder=\"GF-0005\" required>
          <label for=\"nom\">Prénom du client (si commande ancienne)</label>
          <input type=\"text\" id=\"nom\" name=\"nom\">
          <label for=\"courriel\">Courriel du client (si commande ancienne)</label>
          <input type=\"email\" id=\"courriel\" name=\"courriel\">
          <button type=\"submit\">Envoyer la confirmation</button>
        </form>
    ");
    exit;
}

if ($motDePasseAttendu === "" || !hash_equals($motDePasseAttendu, (string)($_POST["mot_de_passe"] ?? ""))) {
    journaliserErreur($erreursLog, "Tentative de mot de passe incorrecte sur confirmer-paiement.php depuis " . ($_SERVER["REMOTE_ADDR"] ?? "IP inconnue") . ".");
    page("Mot de passe incorrect", "<h1>Mot de passe incorrect</h1><p><a href=\"confirmer-paiement.php\">&larr; Réessayer</a></p>");
    exit;
}

$numero = trim((string)($_POST["numero"] ?? ""));
$nomManuel = trim((string)($_POST["nom"] ?? ""));
$courrielManuel = trim((string)($_POST["courriel"] ?? ""));

if ($numero === "") {
    page("Numéro manquant", "<h1>Indique un numéro de commande</h1><p><a href=\"confirmer-paiement.php\">&larr; Réessayer</a></p>");
    exit;
}

$commande = trouverCommande($dossierCommandes, $numero);

$nom = $commande["nom"] ?? $nomManuel;
$courrielBrut = $commande["courriel"] ?? $courrielManuel;
$courriel = filter_var($courrielBrut, FILTER_VALIDATE_EMAIL);
$mode = $commande["mode"] ?? "";

if ($nom === "" || !$courriel) {
    page("Client introuvable", "
        <div class=\"msg err\">Commande <strong>" . e($numero) . "</strong> introuvable dans l'historique. Indique le prénom et le courriel du client pour cette commande plus ancienne.</div>
        <p><a href=\"confirmer-paiement.php\">&larr; Réessayer</a></p>
    ");
    exit;
}

$dejaConfirme = ($commande["paiementConfirme"] ?? false) === true;

$sujet = "Paiement reçu — commande " . $numero . " confirmée";
$ligneCreneau = $mode !== "" ? "\n" . $mode . "\n" : "\n";

$corpsTexte = "Bonjour " . $nom . ",\n\n"
    . "On a bien reçu ton virement Interac pour la commande " . $numero . ". Elle est confirmée !\n"
    . $ligneCreneau
    . "\nAdresse de cueillette : " . $adressePickup . "\n\n"
    . "À très vite,\nL'équipe " . $siteName;

$annee = date("Y");
$nomHtml = e($nom);
$numeroHtml = e($numero);
$modeHtml = $mode !== "" ? '<p style="font-family:Arial,Helvetica,sans-serif;font-size:14px;color:#1F3329;margin:0 0 16px;"><strong>Cueillette :</strong> ' . e($mode) . '</p>' : "";

$corpsHtml = <<<HTML
<!DOCTYPE html>
<html lang="fr-CA">
<head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>{$sujet}</title></head>
<body style="margin:0;padding:0;background:#F7F1E6;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#F7F1E6;">
<tr><td align="center" style="padding:32px 16px;">
<table role="presentation" width="600" cellpadding="0" cellspacing="0" style="max-width:600px;width:100%;background:#FFFFFF;border-radius:16px;overflow:hidden;">
  <tr><td style="background:#1F3329;padding:32px 40px;text-align:center;">
    <div style="font-family:Georgia,'Times New Roman',serif;font-style:italic;font-weight:bold;font-size:26px;color:#FFFFFF;">{$siteName}</div>
    <table role="presentation" cellpadding="0" cellspacing="0" style="margin:14px auto 0;"><tr>
      <td width="36" height="3" style="background:#3F6FB5;font-size:0;line-height:0;">&nbsp;</td>
      <td width="36" height="3" style="background:#FFFFFF;font-size:0;line-height:0;">&nbsp;</td>
      <td width="36" height="3" style="background:#C2473B;font-size:0;line-height:0;">&nbsp;</td>
    </tr></table>
  </td></tr>
  <tr><td style="padding:36px 40px;">
    <p style="font-family:Arial,Helvetica,sans-serif;font-size:15px;color:#1F3329;margin:0 0 4px;">Bonjour {$nomHtml},</p>
    <p style="font-family:Arial,Helvetica,sans-serif;font-size:15px;color:#2C4A3B;margin:0 0 20px;line-height:1.6;">On a bien reçu ton virement Interac pour la commande <strong>{$numeroHtml}</strong>. Elle est confirmée !</p>
    {$modeHtml}
    <p style="font-family:Arial,Helvetica,sans-serif;font-size:14px;color:#1F3329;margin:0 0 24px;"><strong>Adresse de cueillette :</strong> {$adressePickup}</p>
    <p style="font-family:Arial,Helvetica,sans-serif;font-size:13.5px;color:#2C4A3B;margin:0;line-height:1.6;">À très vite,<br><span style="font-family:Georgia,'Times New Roman',serif;font-style:italic;">L'équipe {$siteName}</span></p>
  </td></tr>
  <tr><td style="background:#1F3329;padding:24px 40px;text-align:center;">
    <p style="font-family:Arial,Helvetica,sans-serif;font-size:12px;color:rgba(247,241,230,0.85);margin:0;">
      <a href="mailto:contact@legouterfrancais.com" style="color:#C9A96E;text-decoration:underline;">contact@legouterfrancais.com</a>
    </p>
    <p style="font-family:Arial,Helvetica,sans-serif;font-size:11px;color:rgba(247,241,230,0.5);margin:10px 0 0;">© {$annee} {$siteName}</p>
  </td></tr>
</table>
</td></tr>
</table>
</body>
</html>
HTML;

$succes = envoyerCourrielMultipart(
    $courriel,
    $sujet,
    $corpsTexte,
    $corpsHtml,
    formatAdresseEnTete($siteName, $noReplyFrom),
    $toOwner
);

if (!$succes) {
    journaliserErreur($erreursLog, "Échec de mail() pour la confirmation de paiement (commande " . $numero . ", destinataire : " . $courriel . ").");
}

$donneesMAJ = $commande ?? [];
$donneesMAJ["numeroCommande"] = $numero;
$donneesMAJ["nom"] = $nom;
$donneesMAJ["courriel"] = $courriel;
$donneesMAJ["mode"] = $mode;
$donneesMAJ["paiementConfirme"] = true;
$donneesMAJ["dateConfirmation"] = date("Y-m-d H:i:s");
enregistrerCommande($dossierCommandes, $numero, $donneesMAJ);

if ($succes) {
    page("Confirmation envoyée", "
        <div class=\"msg ok\">Courriel de confirmation envoyé à <strong>" . e($courriel) . "</strong> pour la commande <strong>" . e($numero) . "</strong>" . ($dejaConfirme ? " (déjà confirmée précédemment, renvoyée)" : "") . ".</div>
        <p><a href=\"confirmer-paiement.php\">&larr; Confirmer une autre commande</a></p>
    ");
} else {
    page("Échec de l'envoi", "
        <div class=\"msg err\">L'envoi a échoué. Vérifie data/erreurs.log sur le serveur.</div>
        <p><a href=\"confirmer-paiement.php\">&larr; Réessayer</a></p>
    ");
}
