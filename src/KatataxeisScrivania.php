<?php

declare(strict_types=1);

namespace Drupal\katataxeis;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslationInterface;
use Drupal\Core\Url;
use Drupal\views\Views;
use Drupal\webform\WebformInterface;
use Drupal\webform\WebformSubmissionInterface;

/**
 * Le graduatorie interne viste dalla Scrivania.
 *
 * La posizione non si ricalcola: si esegue la stessa pagina di consultazione
 * che il personale apre dal menù, per l'anno della scheda, e si cerca la riga.
 * Così la Scrivania non può dire un numero diverso da quello della pagina,
 * qualunque cosa cambi nell'ordinamento del CCNI.
 */
final class KatataxeisScrivania {

  /**
   * Per ogni formulario, la vista con cui il personale consulta le graduatorie.
   */
  public const VISTE = [
    'graduatoria_interna_ata' => 'graduatoria_interna_personale_ata',
    'graduatoria_interna_docenti_inf' => 'graduatoria_interna_personale_docenti_infanzia',
    'graduatoria_interna_docenti_pri' => 'graduatoria_interna_personale_docenti_primaria',
    'graduatoria_interna_docenti_scu' => 'graduatoria_interna_personale_docenti_sec_primo_grado',
    'graduatoria_interna_docenti_sc2' => 'graduatoria_interna_personale_docenti_sec_secondo_grado',
  ];

  /**
   * I ruoli che gestiscono il sito, non il personale che compila.
   *
   * I formulari li ammettono per le prove e per compilare a nome d'altri: la
   * Scrivania non chiede a loro di compilare una scheda.
   */
  private const RUOLI_DI_GESTIONE = [
    'authenticated',
    'amministratore',
    'amministrazione_sito',
    'capo_redattore',
    'redattore',
  ];

  /**
   * Quel che si è già calcolato in questa richiesta, per utente.
   *
   * @var array<int, array|null>
   */
  private array $posizioni = [];

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly Connection $database,
    private readonly TimeInterface $time,
    private readonly TranslationInterface $traduzione,
    private readonly DateFormatterInterface $formattatore,
  ) {}

  /**
   * La scheda più recente dell'utente, per anno scolastico.
   */
  public function ultimaScheda(AccountInterface $account): ?WebformSubmissionInterface {
    $formulari = array_keys(katataxeis_formulari_installati());
    if ($account->isAnonymous() || $formulari === []) {
      return NULL;
    }

    $deposito = $this->entityTypeManager->getStorage('webform_submission');
    $sids = $deposito->getQuery()
      ->accessCheck(FALSE)
      ->condition('uid', (int) $account->id())
      ->condition('webform_id', $formulari, 'IN')
      ->condition('in_draft', 0)
      ->execute();

    $ultima = NULL;
    foreach ($deposito->loadMultiple($sids) as $scheda) {
      $chiave = [(string) $scheda->getElementData('anno_scolastico'), (int) $scheda->getCreatedTime()];
      if ($ultima === NULL || $chiave > $ultima[0]) {
        $ultima = [$chiave, $scheda];
      }
    }

    return $ultima[1] ?? NULL;
  }

  /**
   * Dove sta l'utente nella graduatoria della sua scheda più recente.
   *
   * @return array|null
   *   NULL senza schede; altrimenti:
   *   - stato: 'posizione', 'verifica' (scheda non ancora verificata dal
   *     dirigente), 'esclusa' (fuori graduatoria) o 'assente' (verificata ma
   *     non trovata in alcuna graduatoria, per esempio senza profilo).
   *   - anno: l'anno scolastico della scheda.
   *   - formulario: il nome della graduatoria, per esempio «Ata».
   *   - posizione, totale, graduatoria: con stato 'posizione'.
   *   - url: la pagina della graduatoria, se l'utente può aprirla.
   */
  public function miaPosizione(AccountInterface $account): ?array {
    $uid = (int) $account->id();
    if (array_key_exists($uid, $this->posizioni)) {
      return $this->posizioni[$uid];
    }

    $scheda = $this->ultimaScheda($account);
    if ($scheda === NULL) {
      return $this->posizioni[$uid] = NULL;
    }

    $webform_id = $scheda->getWebform()->id();
    $risultato = [
      'stato' => 'verifica',
      'anno' => (string) $scheda->getElementData('anno_scolastico'),
      'formulario' => KATATAXEIS_ORDINI[$webform_id]['graduatoria'] ?? $scheda->getWebform()->label(),
      'url' => NULL,
      'punteggi' => $this->punteggi($scheda),
      // La data dell'ultima modifica: per una scheda verificata, quella della
      // verifica del dirigente.
      'data' => $this->formattatore->format($scheda->getChangedTime(), 'custom', 'd/m/Y'),
    ];

    if ($scheda->getElementData('verifica_graduatoria_ds') !== 'Verificata') {
      return $this->posizioni[$uid] = $risultato;
    }

    $risultato['stato'] = 'assente';
    $vista = self::VISTE[$webform_id] ?? NULL;
    $definizione = $vista ? $this->entityTypeManager->getStorage('view')->load($vista) : NULL;
    if ($definizione === NULL) {
      return $this->posizioni[$uid] = $risultato;
    }

    foreach ($definizione->get('display') as $display_id => $display) {
      $percorso = (string) ($display['display_options']['path'] ?? '');
      // Solo le pagine di una singola graduatoria: l'indice dell'ordine
      // (admin/graduatorie-interne-elenco/ata) elenca le altre.
      if (($display['display_plugin'] ?? '') !== 'page' || substr_count($percorso, '/') < 3) {
        continue;
      }

      $trovata = $this->cercaNellaPagina($vista, $display_id, $scheda, $risultato['anno']);
      if ($trovata === NULL) {
        continue;
      }

      $url = Url::fromUserInput('/' . $percorso);
      $risultato['url'] = $url->access($account) ? $url : NULL;

      if (str_ends_with($percorso, '/esclusi')) {
        $risultato['stato'] = 'esclusa';
        return $this->posizioni[$uid] = $risultato;
      }

      $titolo = (string) ($display['display_title'] ?? '');
      $titolo = trim(str_contains($titolo, ':') ? substr($titolo, strpos($titolo, ':') + 1) : $titolo);
      $gruppo = trim(str_replace('|', ' · ', $trovata['gruppo']), ' ·');

      return $this->posizioni[$uid] = [
        'stato' => 'posizione',
        'posizione' => $trovata['posizione'],
        'totale' => $trovata['totale'],
        'graduatoria' => $gruppo !== '' ? $titolo . ' · ' . $gruppo : $titolo,
      ] + $risultato;
    }

    return $this->posizioni[$uid] = $risultato;
  }

  /**
   * I punteggi parziali e il totale della scheda, calcolati dal formulario.
   *
   * Si leggono i valori salvati, gli stessi che la pagina della graduatoria
   * mostra e ordina: getElementData() ricalcolerebbe i campi calcolati.
   *
   * @return array<string, array{titolo: string, valore: string}>
   *   Per voce titolo e valore, il totale per ultimo; vuoto se il formulario
   *   non ha salvato i punteggi.
   */
  private function punteggi(WebformSubmissionInterface $scheda): array {
    $voci = [
      'totale_anzianita_servizio' => 'Anzianità di servizio',
      'totale_esigenze_famiglia' => 'Esigenze di famiglia',
      'totale_titoli_generali' => 'Titoli',
    ];
    $salvati = $this->database->select('webform_submission_data', 'd')
      ->fields('d', ['name', 'value'])
      ->condition('d.sid', (int) $scheda->id())
      ->condition('d.name', array_merge(array_keys($voci), ['totale_punteggio', 'totale_punteggio_graduatoria']), 'IN')
      ->execute()
      ->fetchAllKeyed();

    $punteggi = [];
    foreach ($voci as $elemento => $titolo) {
      $valore = $salvati[$elemento] ?? NULL;
      if (is_numeric($valore)) {
        $punteggi[$elemento] = ['titolo' => $titolo, 'valore' => $this->numero((float) $valore)];
      }
    }
    // Il totale con cui la pagina ordina la graduatoria.
    $totale = $salvati['totale_punteggio'] ?? NULL;
    if (!is_numeric($totale)) {
      $totale = $salvati['totale_punteggio_graduatoria'] ?? NULL;
    }
    if ($punteggi !== [] && is_numeric($totale)) {
      $punteggi['totale'] = ['titolo' => 'Totale', 'valore' => $this->numero((float) $totale)];
    }
    return $punteggi;
  }

  /**
   * Un punteggio all'italiana, senza decimali inutili.
   */
  private function numero(float $valore): string {
    return rtrim(rtrim(number_format($valore, 2, ',', '.'), '0'), ',');
  }

  /**
   * Cerca la scheda in una pagina di graduatoria, per un anno.
   *
   * @return array|null
   *   Con posizione, totale (nello stesso gruppo) e gruppo; NULL se la scheda
   *   non è in questa pagina.
   */
  private function cercaNellaPagina(string $vista, string $display_id, WebformSubmissionInterface $scheda, string $anno): ?array {
    $view = Views::getView($vista);
    if ($view === NULL || !$view->setDisplay($display_id)) {
      return NULL;
    }

    // Le pagine mettono insieme tutti gli anni, i più recenti per primi: la
    // posizione conta solo dentro l'anno della scheda.
    $ingresso = [];
    foreach ($view->getDisplay()->getOption('filters') ?: [] as $filtro) {
      if (!empty($filtro['exposed']) && str_ends_with((string) ($filtro['table'] ?? ''), '_anno_scolastico')) {
        $ingresso[$filtro['expose']['identifier']] = $anno;
      }
    }
    $view->setExposedInput($ingresso);
    $view->setItemsPerPage(0);
    $view->preExecute();
    $view->execute();
    // Il raggruppamento per classe di concorso o tipologia di sostegno si
    // calcola in katataxeis_views_pre_render(), come quando la pagina si vede.
    katataxeis_views_pre_render($view);

    $posizioni = $view->katataxeisPosizioni ?? [];
    $gruppi = $view->katataxeisGruppi ?? [];
    $trovata = NULL;
    foreach ($view->result as $riga) {
      if (isset($riga->_entity) && (int) $riga->_entity->id() === (int) $scheda->id()) {
        $trovata = $riga;
        break;
      }
    }
    if ($trovata === NULL) {
      $view->destroy();
      return NULL;
    }

    $gruppo = $gruppi[$trovata->index] ?? '';
    $totale = $gruppi
      ? count(array_filter($gruppi, static fn ($chiave) => $chiave === $gruppo))
      : count($view->result);
    $posizione = $posizioni[$trovata->index] ?? ($trovata->index + 1);
    $view->destroy();

    return ['posizione' => (int) $posizione, 'totale' => $totale, 'gruppo' => $gruppo];
  }

  /**
   * Vero se l'utente è fra il personale di almeno una graduatoria.
   *
   * Vale tutto l'anno, a formulari aperti o chiusi: serve a decidere chi
   * vede il riquadro «La mia graduatoria» anche quando è vuoto.
   */
  public function personaleDiGraduatoria(AccountInterface $account): bool {
    if ($account->isAnonymous()) {
      return FALSE;
    }
    foreach ($this->entityTypeManager->getStorage('webform')->loadMultiple(array_keys(katataxeis_formulari_installati())) as $formulario) {
      $ruoli = array_diff($formulario->getAccessRules()['create']['roles'] ?? [], self::RUOLI_DI_GESTIONE);
      if (array_intersect($ruoli, $account->getRoles())) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * I formulari che l'utente potrebbe compilare adesso e non ha compilato.
   *
   * Un formulario chiuso non si propone, e uno sempre aperto solo da gennaio
   * ad aprile: le graduatorie si compilano in una finestra dell'anno, e fuori
   * da quella il richiamo è solo rumore.
   *
   * @return array<int, array{titolo: string, anno: string, url: \Drupal\Core\Url}>
   *   Le schede da compilare.
   */
  public function daCompilare(AccountInterface $account): array {
    if ($account->isAnonymous()) {
      return [];
    }

    $anno = katataxeis_anno_scolastico_graduatoria();
    $mese = (int) date('n', $this->time->getRequestTime());
    $deposito = $this->entityTypeManager->getStorage('webform_submission');
    $voci = [];
    foreach ($this->entityTypeManager->getStorage('webform')->loadMultiple(array_keys(katataxeis_formulari_installati())) as $formulario) {
      if (!$formulario instanceof WebformInterface || !$formulario->isOpen()
        || !$formulario->access('submission_create', $account)) {
        continue;
      }
      // Molte scuole lasciano il formulario sempre aperto: il richiamo vale
      // solo nei mesi in cui le graduatorie si compilano (da gennaio ad
      // aprile), oppure nel periodo che la scuola ha programmato.
      if (!$formulario->isScheduled() && $mese > 4) {
        continue;
      }
      // Si propone solo a chi ha, fra i ruoli ammessi dal formulario, uno del
      // personale: non all'amministratore né ai redattori in quanto tali.
      $ruoli = array_diff($formulario->getAccessRules()['create']['roles'] ?? [], self::RUOLI_DI_GESTIONE);
      if (!array_intersect($ruoli, $account->getRoles())) {
        continue;
      }

      $gia = FALSE;
      $sids = $deposito->getQuery()->accessCheck(FALSE)
        ->condition('uid', (int) $account->id())
        ->condition('webform_id', $formulario->id())
        ->execute();
      foreach ($deposito->loadMultiple($sids) as $scheda) {
        $gia = $gia || $scheda->getElementData('anno_scolastico') === $anno;
      }
      if (!$gia) {
        $voci[] = [
          'titolo' => KATATAXEIS_ORDINI[$formulario->id()]['graduatoria'] ?? $formulario->label(),
          'anno' => $anno,
          'url' => $formulario->toUrl(),
        ];
      }
    }

    return $voci;
  }

  /**
   * Le schede dell'ultimo anno compilato, per graduatoria.
   *
   * @return array
   *   'anno' (l'anno più recente con schede, o NULL) e 'graduatorie': per
   *   ogni formulario installato, anche senza schede, titolo, inviate,
   *   verificate e da_verificare.
   */
  public function conteggi(): array {
    $formulari = array_keys(katataxeis_formulari_installati());
    if ($formulari === []) {
      return ['anno' => NULL, 'graduatorie' => []];
    }

    $base = $this->database->select('webform_submission', 'w');
    $base->join('webform_submission_data', 'a', "a.sid = w.sid AND a.name = 'anno_scolastico'");
    $base->leftJoin('webform_submission_data', 'v', "v.sid = w.sid AND v.name = 'verifica_graduatoria_ds'");
    $base->condition('w.webform_id', $formulari, 'IN');
    $base->condition('w.in_draft', 0);

    // Tutte le graduatorie installate, anche senza schede: chi controlla
    // vede a colpo d'occhio dove non è arrivato niente.
    $graduatorie = [];
    foreach ($formulari as $webform_id) {
      $graduatorie[$webform_id] = [
        'titolo' => KATATAXEIS_ORDINI[$webform_id]['graduatoria'] ?? $webform_id,
        'inviate' => 0,
        'verificate' => 0,
        'da_verificare' => 0,
      ];
    }

    $anno = clone $base;
    $anno->addExpression('MAX(a.value)', 'anno');
    $anno = $anno->execute()->fetchField();
    if (!$anno) {
      return ['anno' => NULL, 'graduatorie' => $graduatorie];
    }

    $base->condition('a.value', $anno);
    $base->addField('w', 'webform_id');
    $base->addExpression('COUNT(*)', 'inviate');
    $base->addExpression("SUM(CASE WHEN v.value = 'Verificata' THEN 0 ELSE 1 END)", 'da_verificare');
    $base->groupBy('w.webform_id');

    foreach ($base->execute() as $riga) {
      $inviate = (int) $riga->inviate;
      $da_verificare = (int) $riga->da_verificare;
      $graduatorie[$riga->webform_id]['inviate'] = $inviate;
      $graduatorie[$riga->webform_id]['da_verificare'] = $da_verificare;
      $graduatorie[$riga->webform_id]['verificate'] = $inviate - $da_verificare;
    }

    return ['anno' => (string) $anno, 'graduatorie' => $graduatorie];
  }

}
