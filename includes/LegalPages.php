<?php
declare(strict_types=1);

final class LegalPages
{
    public const DOCUMENTS = [
        'mentions' => ['Mentions légales', 'building', 'Qui édite et héberge CloudDrop, et comment signaler un problème.'],
        'cgu' => ['Conditions générales d’utilisation', 'file-earmark-text', 'Les règles à connaître pour stocker, partager et télécharger des fichiers.'],
        'confidentialite' => ['Confidentialité', 'shield-lock', 'Les données utilisées par CloudDrop, leur durée de conservation et vos droits.'],
        'cookies' => ['Cookies et stockage local', 'device-ssd', 'Ce que CloudDrop conserve dans votre navigateur et comment le supprimer.'],
        'credits' => ['Crédits', 'code-slash', 'Le projet et les outils qui composent son interface.'],
    ];

    public const SHORT_LABELS = ['cgu' => 'CGU', 'cookies' => 'Cookies'];

    public static function url(string $key): string
    {
        return $key === 'mentions' ? '/informations' : '/informations?page=' . $key;
    }
}
