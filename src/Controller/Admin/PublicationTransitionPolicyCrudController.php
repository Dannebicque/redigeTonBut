<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Entity\Publication\PublicationTransitionPolicy;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractCrudController;
use EasyCorp\Bundle\EasyAdminBundle\Field\BooleanField;
use EasyCorp\Bundle\EasyAdminBundle\Field\IdField;
use EasyCorp\Bundle\EasyAdminBundle\Field\IntegerField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextareaField;

/**
 * @extends AbstractCrudController<PublicationTransitionPolicy>
 */
final class PublicationTransitionPolicyCrudController extends AbstractCrudController
{
    public static function getEntityFqcn(): string
    {
        return PublicationTransitionPolicy::class;
    }

    public function configureCrud(Crud $crud): Crud
    {
        return $crud
            ->setEntityLabelInSingular('Règle de transition 2021/2027')
            ->setEntityLabelInPlural('Matrice de transition 2021/2027')
            ->setDefaultSort(['academicYear' => 'ASC', 'butYear' => 'ASC'])
            ->setEntityPermission('ROLE_GT')
            ->showEntityActionsInlined();
    }

    public function configureFields(string $pageName): iterable
    {
        return [
            IdField::new('id')->hideOnForm(),
            IntegerField::new('academicYear', 'Rentrée universitaire'),
            IntegerField::new('butYear', 'Année BUT (1..3)'),
            IntegerField::new('targetVersionAnnee', 'Programme appliqué (2021 / 2027)'),
            BooleanField::new('isActive', 'Active'),
            TextareaField::new('label', 'Libellé')->hideOnIndex(),
        ];
    }
}
