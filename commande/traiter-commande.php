<?php
declare(strict_types=1);

/**
 * Traite le formulaire de /commande/ :
 *  1) notifie Le Goûter Français par courriel avec le détail complet,
 *  2) envoie un reçu automatique au client,
 *  3) journalise la commande dans data/commandes.csv (dossier protégé).
 */

$toOwner = "contact@legouterfrancais.com";
$siteName = "Le Goûter Français";
$noReplyFrom = "no-reply@legouterfrancais.com";
$logFile = __DIR__ . "/data/commandes.csv";

function champ(string $cle): string {
    return trim((string)($_POST[$cle] ?? ""));
}

function nettoyerEnTete(string $valeur): string {
    // Empêche l'injection d'en-têtes dans les champs utilisés comme From/Reply-To.
    return str_replace(["\r", "\n"], "", $valeur);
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

if ($nom === "" || !$courriel || $telephone === "" || $resume === "") {
    http_response_code(400);
    exit("Il manque des renseignements dans le formulaire. Retourne en arrière et réessaie.");
}

$modeTexte = $mode === "delivery" ? "Livraison" : "Cueillette à Limoilou";
$dateCommande = date("Y-m-d H:i:s");

// ---------- 1) Notification à la boulangerie ----------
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

// ---------- 2) Reçu automatique au client ----------
$sujetClient = "Ta commande chez " . $siteName;
$corpsClient = "Bonjour " . $nom . ",\n\n"
    . "Merci pour ta commande ! Voici le récapitulatif :\n\n"
    . $resume . "\n\n"
    . "Mode : " . $modeTexte . "\n"
    . ($mode === "delivery" ? "Adresse de livraison : " . $adresse . "\n\n" : "\n")
    . "Paiement : virement Interac à contact@legouterfrancais.com, en indiquant ton nom en message. "
    . "On confirme ta commande dès réception du paiement, et on te recontacte pour le créneau de "
    . ($mode === "delivery" ? "livraison" : "cueillette") . ".\n\n"
    . "À très vite,\nL'équipe " . $siteName;

$headersClient = "From: " . $siteName . " <" . $noReplyFrom . ">\r\n"
    . "Reply-To: " . $toOwner . "\r\n"
    . "Content-Type: text/plain; charset=UTF-8";

@mail($courriel, $sujetClient, $corpsClient, $headersClient);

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
