<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tests\Integrational;

use ChamberOrchestra\FormBundle\ApiFormTrait;
use ChamberOrchestra\FormBundle\Extension\TelExtension;
use ChamberOrchestra\FormBundle\Type\Api\MutationForm;
use ChamberOrchestra\FormBundle\Type\BooleanType;
use ChamberOrchestra\FormBundle\View\ValidationFailedView;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\Form\CallbackTransformer;
use Symfony\Component\Form\Extension\Core\Type\TelType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\Extension\HttpFoundation\HttpFoundationExtension;
use Symfony\Component\Form\Extension\Validator\ValidatorExtension;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\Forms;
use Symfony\Component\Form\FormView;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Validation;

final class ApiFormEventsTest extends TestCase
{
    public function testNativeLifecycleOnPostPatchAndValidationFailure(): void
    {
        $factory = Forms::createFormFactoryBuilder()
            ->addExtension(new HttpFoundationExtension())
            ->addExtension(new ValidatorExtension(Validation::createValidator()))
            ->addTypeExtension(new TelExtension())
            ->getFormFactory();
        $requests = new RequestStack();
        $container = new Container();
        $container->set('form.factory', $factory);
        $container->set('request_stack', $requests);
        $controller = new class($container) {
            use ApiFormTrait;

            public function __construct(private Container $container)
            {
            }

            public function submit(array $initial, string $method, callable $callback): mixed
            {
                return $this->handleApiForm(EventMutation::class, $callback, $initial, ['method' => $method]);
            }

            public function errors(FormInterface $form): array
            {
                return $this->serializeFormErrors($form);
            }
        };
        $initial = ['title' => 'old', 'phone' => '+31', 'enabled' => true, 'note' => 'kept'];
        $complete = ['title' => ' abc ', 'dynamic' => ' test ', 'phone' => '+1 (23)', 'enabled' => 'false'];
        foreach ([['POST', $complete], ['PATCH', ['title' => ' update ']], ['POST', ['title' => ' '] + $complete]] as [$method, $input]) {
            EventMutation::$events = [];
            $reference = $factory->create(EventMutation::class, $initial, ['method' => $method]);
            $reference->submit($input, 'PATCH' !== $method);
            $expected = EventMutation::$events;
            EventMutation::$events = [];
            $received = null;
            $requests->push(Request::create('/', $method, [], [], [], ['CONTENT_TYPE' => 'application/json'], \json_encode($input, \JSON_THROW_ON_ERROR)));
            $result = $controller->submit($initial, $method, static function (array $data) use (&$received): void {
                $received = $data;
            });
            $requests->pop();
            self::assertSame($expected, EventMutation::$events);
            foreach (FormEvents::ALIASES as $name) {
                self::assertContains('root:'.$name, $expected);
                self::assertContains('title:'.$name, $expected);
            }
            self::assertLessThan(\array_search('root:'.FormEvents::POST_VALIDATE, $expected, true), \array_search('title:'.FormEvents::POST_VALIDATE, $expected, true));
            if (!$reference->isValid()) {
                self::assertNull($received);
                self::assertInstanceOf(ValidationFailedView::class, $result);
                self::assertEquals(new ValidationFailedView($controller->errors($reference)), $result);
                continue;
            }
            self::assertSame($reference->getData(), $received);
            if ('PATCH' === $method) {
                self::assertSame('kept', $received['note']);
                self::assertSame('UPDATE', $received['title']);
            } else {
                self::assertSame('test', $received['dynamic']);
                self::assertSame('+123', $received['phone']);
                self::assertFalse($received['enabled']);
            }
        }
    }
}

final class EventMutation extends MutationForm
{
    public static array $events = [];

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('phone', TelType::class)->add('enabled', BooleanType::class)
            ->add('title', TextType::class, ['constraints' => [new NotBlank()]]);
        $builder->get('title')->addModelTransformer(new CallbackTransformer(static fn ($v) => $v, static fn ($v) => null === $v ? null : \strtoupper($v)));
        $builder->addEventListener(FormEvents::PRE_SET_DATA, static function (FormEvent $e): void {
            $e->getForm()->add('note', TextType::class);
        });
        $builder->addEventListener(FormEvents::PRE_SUBMIT, static function (FormEvent $e): void {
            $e->getForm()->add('dynamic', TextType::class);
        });
        foreach (['root' => $builder, 'title' => $builder->get('title')] as $id => $node) {
            foreach (FormEvents::ALIASES as $name) {
                $node->addEventListener($name, static function () use ($id, $name): void {
                    self::$events[] = $id.':'.$name;
                }, 2000);
            }
        }
    }

    public function buildView(FormView $view, FormInterface $form, array $options): void
    {
        throw new \LogicException('An API submission should not create an HTML form view.');
    }
}
