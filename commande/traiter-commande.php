<?php
declare(strict_types=1);

/**
 * Traite le formulaire de /commande/ :
 *  1) notifie Le Goûter Français par courriel (texte brut) avec le détail complet,
 *  2) envoie un reçu automatique soigné (HTML + repli texte) au client,
 *  3) journalise la commande dans data/commandes.csv (dossier protégé).
 */

$toOwner = "contact@legouterfrancais.com";
$siteName = "Le Goûter Français";
$noReplyFrom = "no-reply@legouterfrancais.com";
$logFile = __DIR__ . "/data/commandes.csv";
$siteUrl = "https://legouterfrancais.com";

function champ(string $cle): string {
    return trim((string)($_POST[$cle] ?? ""));
}

function tableauChamp(string $cle): array {
    $valeurs = $_POST[$cle] ?? [];
    if (!is_array($valeurs)) {
        return [];
    }
    return array_values(array_filter(array_map("trim", $valeurs), fn($v) => $v !== ""));
}

function nettoyerEnTete(string $valeur): string {
    // Empêche l'injection d'en-têtes dans les champs utilisés comme From/Reply-To.
    return str_replace(["\r", "\n"], "", $valeur);
}

function e(string $valeur): string {
    return htmlspecialchars($valeur, ENT_QUOTES, "UTF-8");
}

/**
 * Envoie un courriel multipart (texte + HTML), compatible avec tous les clients de messagerie.
 */
function envoyerCourrielMultipart(
    string $destinataire,
    string $sujet,
    string $texteBrut,
    string $html,
    string $from,
    string $replyTo
): bool {
    $frontiere = "lgf-" . bin2hex(random_bytes(12));

    $entetes = "From: " . $from . "\r\n"
        . "Reply-To: " . $replyTo . "\r\n"
        . "MIME-Version: 1.0\r\n"
        . "Content-Type: multipart/alternative; boundary=\"" . $frontiere . "\"";

    $corps = "--" . $frontiere . "\r\n"
        . "Content-Type: text/plain; charset=UTF-8\r\n"
        . "Content-Transfer-Encoding: 8bit\r\n\r\n"
        . $texteBrut . "\r\n\r\n"
        . "--" . $frontiere . "\r\n"
        . "Content-Type: text/html; charset=UTF-8\r\n"
        . "Content-Transfer-Encoding: 8bit\r\n\r\n"
        . $html . "\r\n\r\n"
        . "--" . $frontiere . "--";

    return @mail($destinataire, $sujet, $corps, $entetes);
}

/**
 * Construit le reçu HTML soigné envoyé au client, dans les couleurs et la
 * typographie du site (vert sapin / or / crème, serif italique pour les titres).
 *
 * @param array<int, array{nom:string, qte:string, prix:string}> $articles
 * @param array<int, string> $offerts
 */
function construireRecuHtml(
    string $prenomClient,
    array $articles,
    array $offerts,
    string $modeTexte,
    string $adresse,
    string $commentaire,
    string $sousTotal,
    string $livraison,
    string $tps,
    string $tvq,
    bool $cookiesNonTaxables,
    bool $afficherTaxes,
    string $total,
    string $siteName,
    string $siteUrl
): string {
    $ligneArticles = "";
    foreach ($articles as $a) {
        $ligneArticles .= '<tr>'
            . '<td style="font-family:Arial,Helvetica,sans-serif;font-size:14px;color:#1F3329;padding:10px 0;border-bottom:1px solid rgba(31,51,41,0.08);">' . e($a["nom"]) . '</td>'
            . '<td align="center" style="font-family:Arial,Helvetica,sans-serif;font-size:14px;color:#2C4A3B;padding:10px 0;border-bottom:1px solid rgba(31,51,41,0.08);">' . e($a["qte"]) . '</td>'
            . '<td align="right" style="font-family:Arial,Helvetica,sans-serif;font-size:14px;color:#1F3329;padding:10px 0;border-bottom:1px solid rgba(31,51,41,0.08);">' . e($a["prix"]) . '</td>'
            . '</tr>';
    }
    foreach ($offerts as $nomOffert) {
        $ligneArticles .= '<tr>'
            . '<td style="font-family:Arial,Helvetica,sans-serif;font-size:14px;color:#7F5F26;padding:10px 0;border-bottom:1px solid rgba(31,51,41,0.08);">' . e($nomOffert) . ' <em>(offert)</em></td>'
            . '<td align="center" style="font-family:Arial,Helvetica,sans-serif;font-size:14px;color:#7F5F26;padding:10px 0;border-bottom:1px solid rgba(31,51,41,0.08);">1</td>'
            . '<td align="right" style="font-family:Arial,Helvetica,sans-serif;font-size:14px;color:#7F5F26;padding:10px 0;border-bottom:1px solid rgba(31,51,41,0.08);">0,00 $</td>'
            . '</tr>';
    }

    $ligneTotaux = '<tr><td style="font-family:Arial,Helvetica,sans-serif;font-size:14px;color:#2C4A3B;padding:4px 0;">Sous-total</td>'
        . '<td align="right" style="font-family:Arial,Helvetica,sans-serif;font-size:14px;color:#1F3329;padding:4px 0;">' . e($sousTotal) . '</td></tr>';

    if ($livraison !== "") {
        $ligneTotaux .= '<tr><td style="font-family:Arial,Helvetica,sans-serif;font-size:14px;color:#2C4A3B;padding:4px 0;">Livraison</td>'
            . '<td align="right" style="font-family:Arial,Helvetica,sans-serif;font-size:14px;color:#1F3329;padding:4px 0;">' . e($livraison) . '</td></tr>';
    }

    if ($cookiesNonTaxables) {
        $mentionNonTaxable = $afficherTaxes
            ? "Cookies non taxables (6 ou plus) — seule la livraison est taxée"
            : "Cookies non taxables (6 ou plus)";
        $ligneTotaux .= '<tr><td colspan="2" style="font-family:Arial,Helvetica,sans-serif;font-size:12.5px;color:#7F5F26;padding:6px 0 0;font-style:italic;">' . e($mentionNonTaxable) . '</td></tr>';
    }
    if ($afficherTaxes) {
        $ligneTotaux .= '<tr><td style="font-family:Arial,Helvetica,sans-serif;font-size:14px;color:#2C4A3B;padding:4px 0;">TPS (5 %)</td>'
            . '<td align="right" style="font-family:Arial,Helvetica,sans-serif;font-size:14px;color:#1F3329;padding:4px 0;">' . e($tps) . '</td></tr>'
            . '<tr><td style="font-family:Arial,Helvetica,sans-serif;font-size:14px;color:#2C4A3B;padding:4px 0;">TVQ (9,975 %)</td>'
            . '<td align="right" style="font-family:Arial,Helvetica,sans-serif;font-size:14px;color:#1F3329;padding:4px 0;">' . e($tvq) . '</td></tr>';
    }

    $ligneTotaux .= '<tr><td style="font-family:Georgia,\'Times New Roman\',serif;font-style:italic;font-weight:bold;font-size:19px;color:#1F3329;padding:14px 0 0;border-top:1px solid rgba(31,51,41,0.15);">Total</td>'
        . '<td align="right" style="font-family:Georgia,\'Times New Roman\',serif;font-style:italic;font-weight:bold;font-size:19px;color:#1F3329;padding:14px 0 0;border-top:1px solid rgba(31,51,41,0.15);">' . e($total) . '</td></tr>';

    $blocAdresse = $adresse !== ""
        ? '<br><strong>Adresse de livraison :</strong> ' . nl2br(e($adresse))
        : "";

    $blocCommentaire = $commentaire !== ""
        ? '<tr><td style="padding:0 40px 28px;"><table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#F7F1E6;border-radius:12px;"><tr><td style="padding:16px 20px;font-family:Arial,Helvetica,sans-serif;font-size:13.5px;color:#2C4A3B;line-height:1.6;"><strong>Ton commentaire :</strong><br>' . nl2br(e($commentaire)) . '</td></tr></table></td></tr>'
        : "";

    $creneauMot = (strpos($modeTexte, "Livraison") !== false) ? "livraison" : "cueillette";
    $annee = date("Y");

    return <<<HTML
<!DOCTYPE html>
<html lang="fr-CA">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Ta commande chez {$siteName}</title>
</head>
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

  <tr><td style="padding:36px 40px 8px;">
    <p style="font-family:Arial,Helvetica,sans-serif;font-size:15px;color:#1F3329;margin:0 0 4px;">Bonjour {$prenomClient},</p>
    <p style="font-family:Arial,Helvetica,sans-serif;font-size:15px;color:#2C4A3B;margin:0 0 20px;line-height:1.6;">Merci pour ta commande ! Voici ton reçu.</p>
  </td></tr>

  <tr><td style="padding:0 40px;">
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;">
      <tr>
        <td style="font-family:Arial,Helvetica,sans-serif;font-size:11.5px;text-transform:uppercase;letter-spacing:0.08em;color:#7F5F26;font-weight:bold;padding:0 0 10px;border-bottom:1px solid rgba(31,51,41,0.15);">Saveur</td>
        <td align="center" style="font-family:Arial,Helvetica,sans-serif;font-size:11.5px;text-transform:uppercase;letter-spacing:0.08em;color:#7F5F26;font-weight:bold;padding:0 0 10px;border-bottom:1px solid rgba(31,51,41,0.15);">Qté</td>
        <td align="right" style="font-family:Arial,Helvetica,sans-serif;font-size:11.5px;text-transform:uppercase;letter-spacing:0.08em;color:#7F5F26;font-weight:bold;padding:0 0 10px;border-bottom:1px solid rgba(31,51,41,0.15);">Prix</td>
      </tr>
      {$ligneArticles}
    </table>
  </td></tr>

  <tr><td style="padding:20px 40px 0;">
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0">
      {$ligneTotaux}
    </table>
  </td></tr>

  <tr><td style="padding:28px 40px 8px;">
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#F7F1E6;border:1px solid rgba(201,169,110,0.5);border-radius:12px;">
      <tr><td style="padding:18px 20px;font-family:Arial,Helvetica,sans-serif;font-size:13.5px;color:#1F3329;line-height:1.7;">
        <strong>Mode :</strong> {$modeTexte}{$blocAdresse}<br><br>
        <strong>Paiement :</strong> virement Interac à <a href="mailto:contact@legouterfrancais.com" style="color:#7F5F26;">contact@legouterfrancais.com</a>, en indiquant ton nom en message. On confirme ta commande dès réception du paiement, et on te recontacte pour le créneau de {$creneauMot}.
      </td></tr>
    </table>
  </td></tr>

  {$blocCommentaire}

  <tr><td style="padding:28px 40px 36px;text-align:center;">
    <p style="font-family:Arial,Helvetica,sans-serif;font-size:13.5px;color:#2C4A3B;margin:0;line-height:1.6;">À très vite,<br><span style="font-family:Georgia,'Times New Roman',serif;font-style:italic;">L'équipe {$siteName}</span></p>
  </td></tr>

  <tr><td style="background:#1F3329;padding:24px 40px;text-align:center;">
    <p style="font-family:Arial,Helvetica,sans-serif;font-size:12px;color:rgba(247,241,230,0.85);margin:0;">
      <a href="mailto:contact@legouterfrancais.com" style="color:#C9A96E;text-decoration:underline;">contact@legouterfrancais.com</a>
      &nbsp;·&nbsp;
      <a href="https://www.instagram.com/legouterfrancais" style="color:#C9A96E;text-decoration:underline;">Instagram</a>
      &nbsp;·&nbsp;
      <a href="{$siteUrl}/confidentialite/" style="color:#C9A96E;text-decoration:underline;">Confidentialité</a>
    </p>
    <p style="font-family:Arial,Helvetica,sans-serif;font-size:11px;color:rgba(247,241,230,0.5);margin:10px 0 0;">© {$annee} {$siteName}</p>
  </td></tr>

</table>
</td></tr>
</table>
</body>
</html>
HTML;
}

if (($_SERVER["REQUEST_METHOD"] ?? "") !== "POST") {
    http_response_code(405);
    exit("Méthode non autorisée.");
}

// Piège anti-spam : un humain ne remplit jamais ce champ caché.
if (champ("site_web") !== "") {
    header("Location: merci.html");
    exit;
}

$nom = nettoyerEnTete(champ("nom"));
$courrielBrut = champ("courriel");
$courriel = filter_var($courrielBrut, FILTER_VALIDATE_EMAIL);
$telephone = champ("telephone");
$adresse = champ("adresse");
$commentaire = champ("commentaire");
$mode = champ("mode") === "delivery" ? "delivery" : "pickup";
$resume = champ("resume");
$nombreCookies = champ("nombre_cookies");
$sousTotal = champ("sous_total");
$livraison = champ("livraison");
$tps = champ("tps");
$tvq = champ("tvq");
$total = champ("total");

$articlesBruts = tableauChamp("articles");
$offerts = tableauChamp("offerts");
$articles = [];
foreach ($articlesBruts as $ligne) {
    $parties = explode("|", $ligne, 3);
    if (count($parties) === 3) {
        $articles[] = ["nom" => $parties[0], "qte" => $parties[1], "prix" => $parties[2]];
    }
}

if ($nom === "" || !$courriel || $telephone === "" || $resume === "") {
    http_response_code(400);
    exit("Il manque des renseignements dans le formulaire. Retourne en arrière et réessaie.");
}

$modeTexte = $mode === "delivery" ? "Livraison" : "Cueillette à Limoilou";
$dateCommande = date("Y-m-d H:i:s");

function montantVersFloat(string $valeurFormatee): float {
    // "12,34 $" -> 12.34 ; "Gratuite" ou "" -> 0.0
    $nettoye = str_replace([" $", "\xc2\xa0", " "], "", $valeurFormatee);
    $nettoye = str_replace(",", ".", $nettoye);
    return is_numeric($nettoye) ? (float)$nettoye : 0.0;
}

$cookiesNonTaxables = ((int)$nombreCookies) >= 6;
$afficherTaxes = (montantVersFloat($tps) + montantVersFloat($tvq)) > 0.001;

// ---------- 1) Notification à la boulangerie (texte brut, pour un coup d'œil rapide) ----------
$sujetProprio = "Nouvelle commande — " . $nom;
$corpsProprio = "Nouvelle commande reçue le " . $dateCommande . "\n\n"
    . "Client : " . $nom . "\n"
    . "Courriel : " . $courriel . "\n"
    . "Téléphone : " . $telephone . "\n"
    . "Mode : " . $modeTexte . "\n"
    . ($mode === "delivery" ? "Adresse : " . $adresse . "\n" : "")
    . "\n--- Détail de la commande ---\n" . $resume . "\n"
    . ($commentaire !== "" ? "\nCommentaire du client : " . $commentaire . "\n" : "");

$headersProprio = "From: " . $siteName . " <" . $noReplyFrom . ">\r\n"
    . "Reply-To: " . $nom . " <" . $courriel . ">\r\n"
    . "Content-Type: text/plain; charset=UTF-8";

@mail($toOwner, $sujetProprio, $corpsProprio, $headersProprio);

// ---------- 2) Reçu automatique au client (HTML soigné + repli texte) ----------
$sujetClient = "Ta commande chez " . $siteName;

$corpsClientTexte = "Bonjour " . $nom . ",\n\n"
    . "Merci pour ta commande ! Voici le récapitulatif :\n\n"
    . $resume . "\n\n"
    . "Mode : " . $modeTexte . "\n"
    . ($mode === "delivery" ? "Adresse de livraison : " . $adresse . "\n\n" : "\n")
    . "Paiement : virement Interac à contact@legouterfrancais.com, en indiquant ton nom en message. "
    . "On confirme ta commande dès réception du paiement, et on te recontacte pour le créneau de "
    . ($mode === "delivery" ? "livraison" : "cueillette") . ".\n\n"
    . "À très vite,\nL'équipe " . $siteName;

$corpsClientHtml = construireRecuHtml(
    e($nom),
    $articles,
    $offerts,
    $modeTexte,
    $adresse,
    $commentaire,
    $sousTotal,
    $livraison,
    $tps,
    $tvq,
    $cookiesNonTaxables,
    $afficherTaxes,
    $total,
    $siteName,
    $siteUrl
);

envoyerCourrielMultipart(
    $courriel,
    $sujetClient,
    $corpsClientTexte,
    $corpsClientHtml,
    $siteName . " <" . $noReplyFrom . ">",
    $toOwner
);

// ---------- 3) Journal des commandes (CSV, dossier protégé par .htaccess) ----------
$dossierData = __DIR__ . "/data";
if (!is_dir($dossierData)) {
    @mkdir($dossierData, 0755, true);
}
$nouveauFichier = !file_exists($logFile);
$fh = @fopen($logFile, "a");
if ($fh) {
    if ($nouveauFichier) {
        fputcsv($fh, [
            "Date", "Nom", "Courriel", "Téléphone", "Mode", "Adresse",
            "Nombre de cookies", "Sous-total", "Livraison", "TPS", "TVQ", "Total",
            "Commentaire", "Détail",
        ], ";");
    }
    fputcsv($fh, [
        $dateCommande, $nom, $courriel, $telephone, $modeTexte, $adresse,
        $nombreCookies, $sousTotal, $livraison, $tps, $tvq, $total,
        $commentaire, $resume,
    ], ";");
    fclose($fh);
}

header("Location: merci.html");
exit;
