<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Entity\Publication\PublicationEvent;
use EasyCorp\Bundle\EasyAdminBundle\Config\Action;
use EasyCorp\Bundle\EasyAdminBundle\Config\Actions;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Config\Filters;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractCrudController;
use EasyCorp\Bundle\EasyAdminBundle\Field\AssociationField;
use EasyCorp\Bundle\EasyAdminBundle\Field\ChoiceField;
use EasyCorp\Bundle\EasyAdminBundle\Field\DateTimeField;
use EasyCorp\Bundle\EasyAdminBundle\Field\IntegerField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextareaField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use EasyCorp\Bundle\EasyAdminBundle\Filter\ChoiceFilter;
use EasyCorp\Bundle\EasyAdminBundle\Filter\DateTimeFilter;
use EasyCorp\Bundle\EasyAdminBundle\Filter\EntityFilter;

/**
 * Journal d'audit en lecture seule des événements du module de publication ouverte.
 *
 * @extends AbstractCrudController<PublicationEvent>
 */
final class PublicationEventCrudController extends AbstractCrudController
{
    public static function getEntityFqcn(): string
    {
        return PublicationEvent::class;
    }

    public function configureCrud(Crud $crud): Crud
    {
        return $crud
            ->setEntityLabelInSingular('Événement de publication')
            ->setEntityLabelInPlural('Journal d\'audit des publications')
            ->setDefaultSort(['occurredAt' => 'DESC'])
            ->setEntityPermission('ROLE_GT')
            ->showEntityActionsInlined();
    }

    public function configureActions(Actions $actions): Actions
    {
        return $actions
            ->disable(Action::NEW, Action::EDIT, Action::DELETE)
            ->add(Crud::PAGE_INDEX, Action::DETAIL);
    }

    public function configureFilters(Filters $filters): Filters
    {
        return $filters
            ->add(EntityFilter::new('publication', 'Publication'))
            ->add(ChoiceFilter::new('action', 'Action')->setChoices([
                'Génération' => 'generate',
                'Validation' => 'validate',
                'Publication' => 'publish',
                'Remplacement (superseded)' => 'supersede',
                'Déploiement statique' => 'deploy',
                'Reconstruction' => 'rebuild',
                'Association PDF' => 'attach_pdf',
                'Retrait' => 'withdraw',
                'Restauration' => 'restore',
                'Erreur' => 'error',
            ]))
            ->add(DateTimeFilter::new('occurredAt', 'Date'));
    }

    public function configureFields(string $pageName): iterable
    {
        return [
            TextField::new('id', 'ID')->hideOnIndex(),
            DateTimeField::new('occurredAt', 'Date'),
            AssociationField::new('publication', 'Publication'),
            ChoiceField::new('action', 'Action')
                ->setChoices([
                    'generate' => 'generate',
                    'validate' => 'validate',
                    'publish' => 'publish',
                    'supersede' => 'supersede',
                    'deploy' => 'deploy',
                    'rebuild' => 'rebuild',
                    'attach_pdf' => 'attach_pdf',
                    'withdraw' => 'withdraw',
                    'restore' => 'restore',
                    'error' => 'error',
                ])
                ->renderAsBadges([
                    'generate' => 'info',
                    'validate' => 'primary',
                    'publish' => 'success',
                    'supersede' => 'secondary',
                    'deploy' => 'success',
                    'rebuild' => 'info',
                    'attach_pdf' => 'primary',
                    'withdraw' => 'dark',
                    'restore' => 'warning',
                    'error' => 'danger',
                ]),
            TextField::new('previousStatus', 'Statut avant'),
            TextField::new('newStatus', 'Statut après'),
            TextField::new('actorEmailSnapshot', 'Acteur'),
            IntegerField::new('actorUserId', 'ID utilisateur')->hideOnIndex(),
            TextareaField::new('errorMessage', 'Erreur')->hideOnIndex(),
            TextareaField::new('context', 'Contexte')
                ->hideOnIndex()
                ->formatValue(static function (mixed $value): string {
                    if (!is_array($value)) {
                        return '';
                    }

                    return (string) json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                }),
        ];
    }
}
