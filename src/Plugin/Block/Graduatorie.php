<?php

declare(strict_types=1);

namespace Drupal\katataxeis\Plugin\Block;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Block\BlockBase;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Url;
use Drupal\katataxeis\KatataxeisScrivania;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Le graduatorie interne per chi le controlla.
 *
 * Per l'ultimo anno compilato, quante schede sono arrivate in ciascuna
 * graduatoria e quante aspettano la verifica del dirigente.
 *
 * @Block(
 *   id = "katataxeis_graduatorie",
 *   admin_label = @Translation("Katatáxeis — graduatorie interne"),
 *   category = @Translation("Grapheîon")
 * )
 */
final class Graduatorie extends BlockBase implements ContainerFactoryPluginInterface {

  /**
   * La pagina di controllo delle graduatorie.
   */
  public const CONTROLLO = 'view.graduatorie_interne.page_1';

  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    private readonly KatataxeisScrivania $scrivania,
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
    );
  }

  /**
   * {@inheritdoc}
   */
  protected function blockAccess(AccountInterface $account) {
    return AccessResult::allowedIf(Url::fromRoute(self::CONTROLLO)->access($account))
      ->addCacheContexts(['user.roles']);
  }

  /**
   * {@inheritdoc}
   */
  public function build(): array {
    $cache = ['max-age' => 0, 'contexts' => ['user.roles']];
    $conteggi = $this->scrivania->conteggi();

    return [
      '#theme' => 'katataxeis_graduatorie',
      '#anno' => $conteggi['anno'],
      '#graduatorie' => $conteggi['graduatorie'],
      '#da_verificare' => array_sum(array_column($conteggi['graduatorie'], 'da_verificare')),
      '#controllo' => Url::fromRoute(self::CONTROLLO),
      '#attached' => ['library' => ['katataxeis/scrivania']],
      '#cache' => $cache,
    ];
  }

}
