<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tests\Integrational;

use ChamberOrchestra\FormBundle\Type\HiddenEntityType;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Form\FormFactoryInterface;
use Tests\Integrational\Entity\TestUser;

final class HiddenEntityTypeQueryBuilderIntegrationTest extends TestCase
{
    public function testQueryBuilderAndChoiceValueAreUsed(): void
    {
        if (!\class_exists(\Doctrine\Bundle\DoctrineBundle\DoctrineBundle::class)) {
            $this->markTestSkipped('doctrine/doctrine-bundle is required for this integration test.');
        }

        $kernel = new TestKernel('test', true);
        $kernel->boot();

        $container = $kernel->getContainer();
        /** @var EntityManagerInterface $em */
        $em = $container->get(EntityManagerInterface::class);
        $factory = $container->get(FormFactoryInterface::class);

        $schemaTool = new SchemaTool($em);
        $schemaTool->dropSchema([$em->getClassMetadata(TestUser::class)]);
        $schemaTool->createSchema([$em->getClassMetadata(TestUser::class)]);

        $user = new TestUser('user@example.com');
        $em->persist($user);
        $em->flush();

        $form = $factory->create(HiddenEntityType::class, null, [
            'class' => TestUser::class,
            'choice_value' => 'email',
            'data_class' => null,
            'query_builder' => static fn (EntityRepository $repository) => $repository->createQueryBuilder('u'),
        ]);

        $form->submit('user@example.com');

        $kernel->shutdown();

        self::assertSame($user->id, $form->getData()?->id);
    }

    public function testSharedQueryBuilderKeepsScopeAndReusesQueryCache(): void
    {
        $kernel = new TestKernel('test', true);
        $kernel->boot();

        $container = $kernel->getContainer();
        /** @var EntityManagerInterface $em */
        $em = $container->get(EntityManagerInterface::class);
        $factory = $container->get(FormFactoryInterface::class);

        $schemaTool = new SchemaTool($em);
        $schemaTool->dropSchema([$em->getClassMetadata(TestUser::class)]);
        $schemaTool->createSchema([$em->getClassMetadata(TestUser::class)]);

        $a1 = new TestUser('a1@a.test');
        $a2 = new TestUser('a2@a.test');
        $b1 = new TestUser('b1@b.test');
        \array_map($em->persist(...), [$a1, $a2, $b1]);
        $em->flush();

        $em->getConfiguration()->setQueryCache($cache = new ArrayAdapter());
        // Reserve the preferred parameter name and its first suffix for the caller.
        $scoped = $em->getRepository(TestUser::class)->createQueryBuilder('u')
            ->where('u.email LIKE :hidden_id AND u.id <> :hidden_id_1')
            ->setParameter('hidden_id', '%@a.test')
            ->setParameter('hidden_id_1', 0);
        $dqlBefore = $scoped->getDQL();
        $options = ['class' => TestUser::class, 'data_class' => null, 'query_builder' => $scoped];

        $first = $factory->create(HiddenEntityType::class, null, $options);
        $first->submit((string) $a1->id);
        $second = $factory->create(HiddenEntityType::class, null, $options);
        $second->submit((string) $a2->id);
        $foreign = $factory->create(HiddenEntityType::class, null, $options);
        $foreign->submit((string) $b1->id);

        $kernel->shutdown();

        self::assertSame($a1->id, $first->getData()?->id);
        self::assertSame($a2->id, $second->getData()?->id);
        self::assertFalse($foreign->isSynchronized());
        self::assertSame($dqlBefore, $scoped->getDQL());
        self::assertCount(2, $scoped->getParameters());
        self::assertCount(1, $cache->getValues(), 'Changing the submitted ID should reuse the same compiled DQL.');
    }
}
