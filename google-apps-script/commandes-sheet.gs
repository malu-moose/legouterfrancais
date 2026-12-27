/**
 * Le Goûter Français — réception des commandes du site dans Google Sheets.
 *
 * À coller dans Extensions > Apps Script de la feuille "Compta Goûter
 * Français 2027", puis déployer comme application Web (voir les étapes
 * fournies séparément). Ne touche qu'à l'onglet "Commandes site" : il le
 * crée s'il n'existe pas, et n'écrit jamais ailleurs dans le classeur.
 */

// Remplace cette valeur par un jeton secret long et aléatoire (par exemple
// généré avec `openssl rand -hex 32`), IDENTIQUE à celui mis dans
// lgf-config.php sur le serveur. Ne le partage à personne d'autre.
var JETON_ATTENDU = "COLLE_ICI_TON_JETON_SECRET";

var NOM_ONGLET = "Commandes site";

var ENTETES = [
  "Date", "N° commande", "Client", "Courriel", "Mode",
  "Détail des saveurs et quantités", "Nb cookies payés", "Nb cookies offerts",
  "Sous-total", "TPS", "TVQ", "Total", "Payé", "Date du paiement",
];

function doPost(e) {
  var reponse;
  try {
    if (!e || !e.postData || !e.postData.contents) {
      throw new Error("Requête vide.");
    }
    var donnees = JSON.parse(e.postData.contents);

    if (!donnees || donnees.jeton !== JETON_ATTENDU) {
      return sortieJson({ ok: false, erreur: "Jeton invalide." });
    }

    var feuille = obtenirOuCreerOnglet();

    feuille.appendRow([
      donnees.date || new Date(),
      donnees.numeroCommande || "",
      donnees.client || "",
      donnees.courriel || "",
      donnees.mode || "",
      donnees.detail || "",
      donnees.nbPayes || 0,
      donnees.nbOfferts || 0,
      donnees.sousTotal || 0,
      donnees.tps || 0,
      donnees.tvq || 0,
      donnees.total || 0,
      "",
      "",
    ]);

    reponse = { ok: true };
  } catch (erreur) {
    reponse = { ok: false, erreur: String(erreur) };
  }
  return sortieJson(reponse);
}

function doGet(e) {
  return ContentService
    .createTextOutput("Ce point d'entrée n'accepte que des requêtes POST.")
    .setMimeType(ContentService.MimeType.TEXT);
}

function obtenirOuCreerOnglet() {
  var classeur = SpreadsheetApp.getActiveSpreadsheet();
  var feuille = classeur.getSheetByName(NOM_ONGLET);
  if (!feuille) {
    feuille = classeur.insertSheet(NOM_ONGLET);
    feuille.appendRow(ENTETES);
    feuille.setFrozenRows(1);
    feuille.getRange(1, 1, 1, ENTETES.length).setFontWeight("bold");
  }
  return feuille;
}

function sortieJson(objet) {
  return ContentService
    .createTextOutput(JSON.stringify(objet))
    .setMimeType(ContentService.MimeType.JSON);
}

/**
 * Fonction utilitaire : exécute-la une fois manuellement depuis l'éditeur
 * Apps Script (bouton ▶) pour vérifier que l'onglet se crée et qu'une ligne
 * de test s'ajoute, sans passer par le Web ni par le site.
 */
function testerManuellement() {
  var feuille = obtenirOuCreerOnglet();
  feuille.appendRow([
    new Date(), "TEST-0000", "Test manuel", "test@example.com",
    "Cueillette à Limoilou", "L'Authentique x6", 6, 1, 30, 0, 0, 30, "", "",
  ]);
}
