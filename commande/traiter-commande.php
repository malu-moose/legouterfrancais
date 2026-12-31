<?php
declare(strict_types=1);

/**
 * Traite le formulaire de /commande/ :
 *  1) notifie Le Goûter Français par courriel (texte brut) avec le détail complet,
 *  2) envoie un reçu automatique soigné (HTML + repli texte) au client,
 *  3) journalise la commande dans data/commandes.csv (dossier protégé),
 *  4) envoie la commande à la feuille Google Sheets "Commandes site" via
 *     l'application Web Apps Script (voir google-apps-script/commandes-sheet.gs).
 *
 * Les taxes (TPS/TVQ) sont pilotées par config-fiscal.json (réglage public,
 * sans secret). Tant que TAXES_ACTIVES vaut false, aucune taxe n'est
 * calculée ni affichée nulle part (site, reçu, courriel, feuille).
 */

$toOwner = "contact@legouterfrancais.com";
$siteName = "Le Goûter Français";
$noReplyFrom = "no-reply@legouterfrancais.com";
$logFile = __DIR__ . "/data/commandes.csv";
$erreursLog = __DIR__ . "/data/erreurs.log";
$siteUrl = "https://legouterfrancais.com";
$adressePickup = "225 rue des Pins Est, Québec, G1L 1T1";
$interacTel = "418 478-5462";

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

/**
 * Encode un sujet ou un nom affiché pour un en-tête de courriel (Subject,
 * From, Reply-To). mail() n'encode pas l'UTF-8 automatiquement : un accent
 * ou un tiret long non encodé fait rejeter le message par le serveur
 * destinataire ("550 Subject contains invalid characters").
 */
function encoderEnTeteUtf8(string $texte): string {
    $texte = nettoyerEnTete($texte);
    if ($texte === "" || mb_check_encoding($texte, "ASCII")) {
        return $texte;
    }
    return "=?UTF-8?B?" . base64_encode($texte) . "?=";
}

function formatAdresseEnTete(string $nomAffiche, string $email): string {
    return encoderEnTeteUtf8($nomAffiche) . " <" . $email . ">";
}

function e(string $valeur): string {
    return htmlspecialchars($valeur, ENT_QUOTES, "UTF-8");
}

function montantVersFloat(string $valeurFormatee): float {
    // "12,34 $" -> 12.34 ; "Gratuite" ou "" -> 0.0
    $nettoye = str_replace([" $", "\xc2\xa0", " "], "", $valeurFormatee);
    $nettoye = str_replace(",", ".", $nettoye);
    return is_numeric($nettoye) ? (float)$nettoye : 0.0;
}

function formatMontant(float $valeur): string {
    return number_format($valeur, 2, ",", "") . " $";
}

function journaliserErreur(string $fichier, string $message): void {
    $dossier = dirname($fichier);
    if (!is_dir($dossier)) {
        @mkdir($dossier, 0755, true);
    }
    @file_put_contents($fichier, date("Y-m-d H:i:s") . " — " . $message . "\n", FILE_APPEND);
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

    // quoted-printable (et non 8bit) : découpe automatiquement les lignes
    // trop longues, qui faisaient rejeter le message par le serveur
    // distant ("message has lines too long for transport").
    $corps = "--" . $frontiere . "\r\n"
        . "Content-Type: text/plain; charset=UTF-8\r\n"
        . "Content-Transfer-Encoding: quoted-printable\r\n\r\n"
        . quoted_printable_encode($texteBrut) . "\r\n\r\n"
        . "--" . $frontiere . "\r\n"
        . "Content-Type: text/html; charset=UTF-8\r\n"
        . "Content-Transfer-Encoding: quoted-printable\r\n\r\n"
        . quoted_printable_encode($html) . "\r\n\r\n"
        . "--" . $frontiere . "--";

    return @mail($destinataire, encoderEnTeteUtf8($sujet), $corps, $entetes);
}

/**
 * Envoie la commande à la feuille Google Sheets via l'application Web
 * Apps Script. N'échoue jamais la commande : une erreur est seulement
 * journalisée (voir data/erreurs.log).
 */
function envoyerCommandeVersSheet(string $url, string $jeton, array $donnees, string $fichierErreurs): void {
    if ($url === "" || $jeton === "") {
        return; // Pas encore configuré : on ignore silencieusement.
    }

    $corpsJson = json_encode(array_merge($donnees, ["jeton" => $jeton]), JSON_UNESCAPED_UNICODE);
    if ($corpsJson === false) {
        journaliserErreur($fichierErreurs, "Échec d'encodage JSON pour l'envoi vers Google Sheet.");
        return;
    }

    $reponse = false;
    $messageErreur = "";

    if (function_exists("curl_init")) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $corpsJson,
            CURLOPT_HTTPHEADER => ["Content-Type: application/json"],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_TIMEOUT => 10,
        ]);
        $reponse = curl_exec($ch);
        if ($reponse === false) {
            $messageErreur = "cURL : " . curl_error($ch);
        }
        curl_close($ch);
    } else {
        $contexte = stream_context_create([
            "http" => [
                "method" => "POST",
                "header" => "Content-Type: application/json\r\n",
                "content" => $corpsJson,
                "timeout" => 10,
                "ignore_errors" => true,
            ],
        ]);
        $reponse = @file_get_contents($url, false, $contexte);
        if ($reponse === false) {
            $messageErreur = "file_get_contents (pas de cURL disponible sur ce serveur).";
        }
    }

    if ($reponse === false) {
        journaliserErreur($fichierErreurs, "Échec d'envoi de la commande vers Google Sheet : " . $messageErreur);
        return;
    }

    // La requête HTTP a abouti, mais ça ne veut pas dire qu'Apps Script a
    // réellement écrit la ligne (jeton refusé, redirection vers une page de
    // connexion Google si le déploiement n'est pas "Anyone", erreur interne
    // du script...) : on vérifie le contenu réel de la réponse.
    $donneesReponse = json_decode((string)$reponse, true);
    if (!is_array($donneesReponse) || ($donneesReponse["ok"] ?? false) !== true) {
        journaliserErreur(
            $fichierErreurs,
            "Google Sheet a répondu sans confirmer l'écriture. Réponse reçue : " . substr((string)$reponse, 0, 500)
        );
    }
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
    string $numeroCommande,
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
    bool $taxesActives,
    string $tpsNumero,
    string $tvqNumero,
    string $adressePickup,
    string $interacTel,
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

    $blocNumerosTaxes = "";
    if ($taxesActives && ($tpsNumero !== "" || $tvqNumero !== "")) {
        $blocNumerosTaxes = '<tr><td style="padding:0 40px 28px;text-align:center;">'
            . '<p style="font-family:Arial,Helvetica,sans-serif;font-size:11.5px;color:rgba(31,51,41,0.55);margin:0;">'
            . ($tpsNumero !== "" ? "N&deg; TPS : " . e($tpsNumero) : "")
            . ($tpsNumero !== "" && $tvqNumero !== "" ? " &nbsp;&middot;&nbsp; " : "")
            . ($tvqNumero !== "" ? "N&deg; TVQ : " . e($tvqNumero) : "")
            . '</p></td></tr>';
    }

    $annee = date("Y");
    $numeroCommandeHtml = e($numeroCommande);
    $adressePickupHtml = e($adressePickup);
    $interacTelHtml = e($interacTel);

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
    <p style="font-family:Arial,Helvetica,sans-serif;font-size:15px;color:#2C4A3B;margin:0 0 6px;line-height:1.6;">Merci pour ta commande ! Voici ton reçu.</p>
    <p style="font-family:Arial,Helvetica,sans-serif;font-size:12.5px;color:#7F5F26;font-weight:bold;margin:0 0 20px;">N° de commande : {$numeroCommandeHtml}</p>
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
        <strong>Cueillette :</strong> {$modeTexte}{$blocAdresse}<br>
        <strong>Adresse :</strong> {$adressePickupHtml}<br><br>
        <strong>Paiement :</strong> virement Interac au {$interacTelHtml}, en indiquant ton nom en message. On confirme ta commande dès réception du paiement.
      </td></tr>
    </table>
  </td></tr>

  {$blocCommentaire}
  {$blocNumerosTaxes}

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

// Les commandes n'ouvrent que le 1er janvier 2027 à 10 h — même garde-fou
// que côté client (bouton désactivé), au cas où quelqu'un contournerait le JS.
$ouvertureCommandes = new DateTime("2027-01-01 10:00:00", new DateTimeZone("America/Toronto"));
if (new DateTime("now", new DateTimeZone("America/Toronto")) < $ouvertureCommandes) {
    http_response_code(403);
    exit("Les commandes ouvrent le vendredi 1er janvier à 10 h.");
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
$adresse = ""; // Livraison retirée pour le moment : pas d'adresse collectée.
$commentaire = champ("commentaire");
$creneau = nettoyerEnTete(champ("creneau"));
$resume = champ("resume");
$nombreCookies = champ("nombre_cookies");
$sousTotal = champ("sous_total");
$livraison = ""; // Livraison retirée pour le moment : jamais de frais.

$articlesBruts = tableauChamp("articles");
$offerts = tableauChamp("offerts");
$articles = [];
foreach ($articlesBruts as $ligne) {
    $parties = explode("|", $ligne, 3);
    if (count($parties) === 3) {
        $articles[] = ["nom" => $parties[0], "qte" => $parties[1], "prix" => $parties[2]];
    }
}

if ($nom === "" || !$courriel || $telephone === "" || $resume === "" || $creneau === "") {
    http_response_code(400);
    exit("Il manque des renseignements dans le formulaire. Retourne en arrière et réessaie.");
}

$modeTexte = "Cueillette à Limoilou — " . $creneau;
$dateCommande = date("Y-m-d H:i:s");

// ---------- Numéro de commande (séquentiel, basé sur le nombre de lignes
// déjà dans le CSV) — utilisé dans le CSV, le courriel client et la feuille. ----------
$dossierData = __DIR__ . "/data";
if (!is_dir($dossierData)) {
    @mkdir($dossierData, 0755, true);
}
$nombreCommandesExistantes = 0;
if (file_exists($logFile)) {
    $lignesExistantes = @file($logFile, FILE_SKIP_EMPTY_LINES);
    if ($lignesExistantes !== false) {
        $nombreCommandesExistantes = max(0, count($lignesExistantes) - 1); // moins la ligne d'en-tête
    }
}
// Décalage pour tenir compte de commandes déjà passées hors du site
// (ex. en personne, par message). À remettre à 0 une fois rattrapé.
$decalageNumeroCommande = 4;
$numeroCommande = sprintf("GF-%04d", $nombreCommandesExistantes + 1 + $decalageNumeroCommande);

// ---------- Réglage fiscal (public, sans secret) ----------
$configFiscalPath = __DIR__ . "/config-fiscal.json";
$configFiscal = [];
if (is_file($configFiscalPath)) {
    $contenu = file_get_contents($configFiscalPath);
    $decode = $contenu !== false ? json_decode($contenu, true) : null;
    if (is_array($decode)) {
        $configFiscal = $decode;
    }
}
$taxesActives = (bool)($configFiscal["TAXES_ACTIVES"] ?? false);
$tpsNumero = (string)($configFiscal["TPS_NUMERO"] ?? "");
$tvqNumero = (string)($configFiscal["TVQ_NUMERO"] ?? "");
$dateActivationTvq = (string)($configFiscal["DATE_ACTIVATION_TVQ"] ?? "");

// ---------- Calcul des taxes, recalculé côté serveur (jamais de confiance
// aveugle dans les montants envoyés par le navigateur) ----------
$sousTotalFloat = montantVersFloat($sousTotal);
$livraisonFloat = montantVersFloat($livraison);
$nbPayes = (int)$nombreCookies;
$nbOfferts = count($offerts);

$cookiesTaxables = $taxesActives && $nbPayes >= 1 && $nbPayes <= 5;
$taxBase = ($cookiesTaxables ? $sousTotalFloat : 0.0) + ($taxesActives ? $livraisonFloat : 0.0);
$gstFloat = $taxesActives ? round($taxBase * 0.05, 2) : 0.0;

$qstActive = false;
if ($taxesActives && $dateActivationTvq !== "") {
    try {
        $qstActive = (new DateTime("now")) >= (new DateTime($dateActivationTvq));
    } catch (Exception $e) {
        $qstActive = false;
    }
}
$qstFloat = $qstActive ? round($taxBase * 0.09975, 2) : 0.0;

$totalFloat = $sousTotalFloat + $livraisonFloat + $gstFloat + $qstFloat;

$tps = formatMontant($gstFloat);
$tvq = formatMontant($qstFloat);
$total = formatMontant($totalFloat);

$cookiesNonTaxables = $taxesActives && $nbPayes >= 6;
$afficherTaxes = ($gstFloat + $qstFloat) > 0.001;

// ---------- 1) Notification à la boulangerie (texte brut, pour un coup d'œil rapide) ----------
$sujetProprio = "Nouvelle commande " . $numeroCommande . " — " . $nom;
$corpsProprio = "Nouvelle commande reçue le " . $dateCommande . "\n\n"
    . "N° commande : " . $numeroCommande . "\n"
    . "Client : " . $nom . "\n"
    . "Courriel : " . $courriel . "\n"
    . "Téléphone : " . $telephone . "\n"
    . "Mode : " . $modeTexte . "\n"
    . "\n--- Détail de la commande ---\n" . $resume . "\n"
    . ($commentaire !== "" ? "\nCommentaire du client : " . $commentaire . "\n" : "");

$headersProprio = "From: " . formatAdresseEnTete($siteName, $noReplyFrom) . "\r\n"
    . "Reply-To: " . formatAdresseEnTete($nom, $courriel) . "\r\n"
    . "Content-Type: text/plain; charset=UTF-8\r\n"
    . "Content-Transfer-Encoding: quoted-printable";

$succesMailProprio = @mail($toOwner, encoderEnTeteUtf8($sujetProprio), quoted_printable_encode($corpsProprio), $headersProprio);
if (!$succesMailProprio) {
    journaliserErreur($erreursLog, "Échec de mail() pour la notification au propriétaire (destinataire : " . $toOwner . ").");
}

// ---------- 2) Reçu automatique au client (HTML soigné + repli texte) ----------
$sujetClient = "Ta commande " . $numeroCommande . " chez " . $siteName;

$corpsClientTexte = "Bonjour " . $nom . ",\n\n"
    . "Merci pour ta commande ! Voici le récapitulatif :\n\n"
    . "N° de commande : " . $numeroCommande . "\n\n"
    . $resume . "\n\n"
    . "Cueillette : " . $modeTexte . "\n"
    . "Adresse : " . $adressePickup . "\n\n"
    . "Paiement : virement Interac au " . $interacTel . ", en indiquant ton nom en message. "
    . "On confirme ta commande dès réception du paiement.\n\n"
    . "À très vite,\nL'équipe " . $siteName;

$corpsClientHtml = construireRecuHtml(
    e($nom),
    $numeroCommande,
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
    $taxesActives,
    $tpsNumero,
    $tvqNumero,
    $adressePickup,
    $interacTel,
    $siteName,
    $siteUrl
);

$succesMailClient = envoyerCourrielMultipart(
    $courriel,
    $sujetClient,
    $corpsClientTexte,
    $corpsClientHtml,
    formatAdresseEnTete($siteName, $noReplyFrom),
    $toOwner
);
if (!$succesMailClient) {
    journaliserErreur($erreursLog, "Échec de mail() pour le reçu au client (destinataire : " . $courriel . ").");
}

// ---------- 3) Journal des commandes (CSV, dossier protégé par .htaccess) ----------
$nouveauFichier = !file_exists($logFile);
$fh = @fopen($logFile, "a");
if ($fh) {
    if ($nouveauFichier) {
        fputcsv($fh, [
            "Date", "N° commande", "Nom", "Courriel", "Téléphone", "Mode", "Adresse",
            "Nombre de cookies", "Sous-total", "Livraison", "TPS", "TVQ", "Total",
            "Commentaire", "Détail",
        ], ";");
    }
    fputcsv($fh, [
        $dateCommande, $numeroCommande, $nom, $courriel, $telephone, $modeTexte, $adresse,
        $nombreCookies, $sousTotal, $livraison, $tps, $tvq, $total,
        $commentaire, $resume,
    ], ";");
    fclose($fh);
}

// ---------- 4) Envoi vers Google Sheets (après le CSV, jamais bloquant) ----------
$configSecretPath = dirname(__DIR__, 2) . "/lgf-config.php";
$configSecret = is_file($configSecretPath) ? (include $configSecretPath) : [];
$sheetWebhookUrl = is_array($configSecret) ? (string)($configSecret["sheet_webhook_url"] ?? "") : "";
$sheetToken = is_array($configSecret) ? (string)($configSecret["sheet_token"] ?? "") : "";

envoyerCommandeVersSheet($sheetWebhookUrl, $sheetToken, [
    "date" => $dateCommande,
    "numeroCommande" => $numeroCommande,
    "client" => $nom,
    "courriel" => $courriel,
    "mode" => $modeTexte,
    "detail" => $resume,
    "nbPayes" => $nbPayes,
    "nbOfferts" => $nbOfferts,
    "sousTotal" => $sousTotalFloat,
    "tps" => $gstFloat,
    "tvq" => $qstFloat,
    "total" => $totalFloat,
], $erreursLog);

header("Location: merci.html");
exit;
