<?php
declare(strict_types=1);

namespace CatalogMatch\Matcher\Verticals;

/**
 * Coordinates domain-specific B2B vertical parsers.
 */
class VerticalRegistry
{
    public const VERTICALS = [
        'metal_endustri'      => 'Metal, Sac, Profil & Bağlantı Elemanları',
        'elektrik_salt'       => 'Elektrik, Şalt & Otomasyon',
        'otomotiv_yedek'      => 'Otomotiv Yedek Parça & Madeni Yağ',
        'medikal_sarf'        => 'Medikal & Sağlık Sarf Malzemesi',
        'hirdavat_asindirici' => 'Hırdavat, Aşındırıcı & Yapı Kimyasalları',
    ];

    public static function applyAll(string $norm, array $attrs, ?string $preferredVertical = null): array
    {
        if ($preferredVertical === 'elektrik_salt') {
            return ElectricalParser::extract($norm, $attrs);
        }
        if ($preferredVertical === 'otomotiv_yedek') {
            return AutomotiveParser::extract($norm, $attrs);
        }
        if ($preferredVertical === 'medikal_sarf') {
            return MedicalParser::extract($norm, $attrs);
        }
        if ($preferredVertical === 'hirdavat_asindirici') {
            return HardwareParser::extract($norm, $attrs);
        }

        // Auto-run all domain extractors in clean precedence order
        $attrs = MedicalParser::extract($norm, $attrs);
        $attrs = AutomotiveParser::extract($norm, $attrs);
        $attrs = ElectricalParser::extract($norm, $attrs);
        $attrs = HardwareParser::extract($norm, $attrs);

        return $attrs;
    }
}
