<?php

declare(strict_types=1);

namespace Drupal\katataxeis\Plugin\Block;

use Drupal\Core\Block\BlockBase;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Url;
use Drupal\katataxeis\KatataxeisScrivania;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Il posto dell'utente nella sua graduatoria interna.
 *
 * Con la scheda verificata, la posizione e su quanti; prima della verifica,
 * che si aspetta il dirigente; con un formulario aperto e non ancora
 * compilato per l'anno della mobilità, il richiamo a compilarlo.
 *
 * @Block(
 *   id = "katataxeis_mia_graduatoria",
 *   admin_label = @Translation("Katatáxeis — la mia graduatoria"),
 *   category = @Translation("Grapheîon")
 * )
 */
final class MiaGraduatoria extends BlockBase implements ContainerFactoryPluginInterface {

  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    private readonly KatataxeisScrivania $scrivania,
    private readonly AccountInterface $utente,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    return new static(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get('katataxeis.scrivania'),
      $container->get('current_user'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function build(): array {
    $cache = ['max-age' => 0, 'contexts' => ['user']];
    $posizione = $this->scrivania->miaPosizione($this->utente);
    $da_compilare = $this->scrivania->daCompilare($this->utente);
    // Il riquadro resta anche vuoto, ma solo per chi è personale di una
    // graduatoria: a un amministratore o a un redattore non direbbe nulla.
    if ($posizione === NULL && $da_compilare === [] && !$this->scrivania->personaleDiGraduatoria($this->utente)) {
      return ['#cache' => $cache];
    }
    $elenco = Url::fromUserInput('/admin/graduatorie-interne-elenco');

    return [
      '#theme' => 'katataxeis_mia_graduatoria',
      '#posizione' => $posizione,
      '#da_compilare' => $da_compilare,
      '#elenco' => $elenco->access($this->utente) ? $elenco : NULL,
      '#attached' => ['library' => ['katataxeis/scrivania']],
      '#cache' => $cache,
    ];
  }

}
