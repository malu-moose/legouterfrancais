<?php
declare(strict_types=1);

/**
 * Fonctions utilitaires partagées entre traiter-commande.php et
 * confirmer-paiement.php (courriels, échappement, journalisation).
 */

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
