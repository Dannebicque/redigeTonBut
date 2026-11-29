<?php

declare(strict_types=1);

namespace App\Tests\Publication;

use App\Entity\Departement;
use App\Publication\Normalizer\SpecialiteSlugResolver;
use PHPUnit\Framework\TestCase;

final class SpecialiteSlugResolverTest extends TestCase
{
    public function testVersionSpecificSlugsAndBidirectionalAliases(): void
    {
        $resolver = new SpecialiteSlugResolver();

        $mlt = (new Departement())->setSigle('MLT');
        $mlt->setLibelle('Management de la Logistique et des Transports');
        self::assertSame('glt', $resolver->resolveCanonicalSlug($mlt, 2021));
        self::assertSame('mlt', $resolver->resolveCanonicalSlug($mlt, 2027));
        self::assertSame('mlt', $resolver->resolvePrimarySlug($mlt));
        self::assertSame('GLT', $resolver->resolveVersionSigle($mlt, 2021));
        self::assertSame('MLT', $resolver->resolveVersionSigle($mlt, 2027));
        self::assertSame(['mlt'], $resolver->getAliases($mlt, 2021));
        self::assertSame(['glt'], $resolver->getAliases($mlt, 2027));
        self::assertSame(['glt'], $resolver->getAliases($mlt));

        $mt2e = (new Departement())->setSigle('MT2E');
        self::assertSame('gte', $resolver->resolveCanonicalSlug($mt2e, 2021));
        self::assertSame('mt2e', $resolver->resolveCanonicalSlug($mt2e, 2027));
        self::assertSame(['mt2e'], $resolver->getAliases($mt2e, 2021));

        $pack = (new Departement())->setSigle('PACK');
        self::assertSame('pec', $resolver->resolveCanonicalSlug($pack, 2021));
        self::assertSame('pack', $resolver->resolveCanonicalSlug($pack, 2027));

        $sd = (new Departement())->setSigle('SD');
        self::assertSame('stid', $resolver->resolveCanonicalSlug($sd, 2021));
        self::assertSame('sd', $resolver->resolveCanonicalSlug($sd, 2027));

        $gcgp = (new Departement())->setSigle('GCGP');
        self::assertSame('gccp', $resolver->resolveCanonicalSlug($gcgp, 2021));
        self::assertSame('gcgp', $resolver->resolveCanonicalSlug($gcgp, 2027));

        $infocom = (new Departement())->setSigle('Info-Com');
        self::assertSame('info-com', $resolver->resolveCanonicalSlug($infocom, 2021));
        self::assertSame('info-com', $resolver->resolveCanonicalSlug($infocom, 2027));
        self::assertSame(['infocom'], $resolver->getAliases($infocom));

        $mmi = (new Departement())->setSigle('MMI');
        self::assertSame('mmi', $resolver->resolveCanonicalSlug($mmi, 2021));
        self::assertSame('mmi', $resolver->resolveCanonicalSlug($mmi, 2027));
        self::assertSame([], $resolver->getAliases($mmi));
    }
}
