<?php

/**
 * NewsletterSuscribersSeeder.php
 */

namespace Newsletter\Seeds;

use Newsletter\Mappers\NewsletterSuscriberMapper;
use Newsletter\NewsletterRoutes;
use Terminal\Seeding\ModuleSeeder;
use Terminal\Seeding\SeedContext;

/**
 * NewsletterSuscribersSeeder.
 *
 * Contactos de prueba. El correo usa el dominio reservado `.invalid`, que no se entrega nunca;
 * la mitad acepta comunicaciones, y la mitad tiene historial: los demás son como los registros de antes de que existiera.
 *
 * @package     Newsletter\Seeds
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
class NewsletterSuscribersSeeder extends ModuleSeeder
{

    public function mapper(): string
    {
        return NewsletterSuscriberMapper::class;
    }

    public function markerColumn(): string
    {
        return 'name';
    }

    public function defaultCount(): int
    {
        return 8;
    }

    /**
     * Con el boletín apagado no siembra: su tabla no se toca (H381).
     *
     * @return bool
     */
    public function enabled(): bool
    {
        return NewsletterRoutes::enabled();
    }

    /**
     * @param int $index
     * @param SeedContext $context
     * @return array<string,mixed>
     */
    public function row(int $index, SeedContext $context): array
    {
        $row = [
            'name' => $this->text('contacto', $index),
            'email' => $this->text('contacto', $index) . '@example.invalid',
            'acceptUpdates' => $index % 2 === 0 ? NewsletterSuscriberMapper::ACCEPT_UPDATES_YES : NewsletterSuscriberMapper::ACCEPT_UPDATES_NO,
        ];
        //El último cambio es el que dice `acceptUpdates`.
        $history = match ($index % 4) {
            0 => [
                $this->change(40, false, NewsletterSuscriberMapper::CONSENT_ORIGIN_CONTACT),
                $this->change(12, true, NewsletterSuscriberMapper::CONSENT_ORIGIN_SUBSCRIPTION),
            ],
            1 => [
                $this->change(35, true, NewsletterSuscriberMapper::CONSENT_ORIGIN_CONTACT),
                $this->change(5, false, NewsletterSuscriberMapper::CONSENT_ORIGIN_PANEL),
            ],
            default => null,
        };
        return $history !== null ? $row + ['consentHistory' => $history] : $row;
    }

    /**
     * Un cambio del historial, con la forma en que se guarda.
     *
     * @param int $daysAgo
     * @param bool $accepts
     * @param string $origin
     * @return array{date:string,accepts:bool,origin:string}
     */
    private function change(int $daysAgo, bool $accepts, string $origin): array
    {
        return ['date' => (new \DateTime("-{$daysAgo} days"))->format('Y-m-d H:i:s'), 'accepts' => $accepts, 'origin' => $origin];
    }

}
