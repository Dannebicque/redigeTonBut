<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Entity\Publication\ProgrammePublication;
use App\Entity\User;
use App\Entity\Version;
use App\Publication\Enum\PdfOfficialStatus;
use App\Publication\Enum\PublicationFormat;
use App\Publication\Enum\PublicationStatus;
use App\Publication\Publisher\ExportBundleCoordinator;
use App\Publication\Service\PublicationWorkflowManager;
use App\Repository\VersionRepository;
use App\Security\PublicationVoter;
use EasyCorp\Bundle\EasyAdminBundle\Config\Action;
use EasyCorp\Bundle\EasyAdminBundle\Config\Actions;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Config\Filters;
use EasyCorp\Bundle\EasyAdminBundle\Context\AdminContext;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractCrudController;
use EasyCorp\Bundle\EasyAdminBundle\Field\AssociationField;
use EasyCorp\Bundle\EasyAdminBundle\Field\BooleanField;
use EasyCorp\Bundle\EasyAdminBundle\Field\ChoiceField;
use EasyCorp\Bundle\EasyAdminBundle\Field\DateTimeField;
use EasyCorp\Bundle\EasyAdminBundle\Field\IntegerField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextareaField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use EasyCorp\Bundle\EasyAdminBundle\Field\UrlField;
use EasyCorp\Bundle\EasyAdminBundle\Filter\BooleanFilter;
use EasyCorp\Bundle\EasyAdminBundle\Filter\ChoiceFilter;
use EasyCorp\Bundle\EasyAdminBundle\Filter\EntityFilter;
use EasyCorp\Bundle\EasyAdminBundle\Filter\NumericFilter;
use EasyCorp\Bundle\EasyAdminBundle\Router\AdminUrlGenerator;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;

/**
 * @extends AbstractCrudController<ProgrammePublication>
 */
final class PublicationCrudController extends AbstractCrudController
{
    public function __construct(
        private readonly PublicationWorkflowManager $workflowManager,
        private readonly ExportBundleCoordinator $bundleCoordinator,
        private readonly AdminUrlGenerator $adminUrlGenerator,
        private readonly VersionRepository $versionRepository,
        #[Autowire('%publication.export_dir%')]
        private readonly string $exportDir,
    ) {
    }

    public static function getEntityFqcn(): string
    {
        return ProgrammePublication::class;
    }

    public function configureCrud(Crud $crud): Crud
    {
        return $crud
            ->setEntityLabelInSingular('Publication ouverte')
            ->setEntityLabelInPlural('Publications ouvertes')
            ->setDefaultSort(['generatedAt' => 'DESC'])
            ->setEntityPermission('ROLE_GT')
            ->showEntityActionsInlined();
    }

    public function configureFilters(Filters $filters): Filters
    {
        return $filters
            ->add(EntityFilter::new('departement', 'Spécialité'))
            ->add(NumericFilter::new('versionAnnee', 'Version PN'))
            ->add(ChoiceFilter::new('status', 'Statut')->setChoices([
                'En génération' => PublicationStatus::GENERATING->value,
                'Générée' => PublicationStatus::GENERATED->value,
                'Validée' => PublicationStatus::VALIDATED->value,
                'Publiée' => PublicationStatus::PUBLISHED->value,
                'Archivée' => PublicationStatus::SUPERSEDED->value,
                'Retirée' => PublicationStatus::WITHDRAWN->value,
                'Erreur' => PublicationStatus::ERROR->value,
            ]))
            ->add(BooleanFilter::new('isCurrentForVersion', 'Active'))
            ->add(ChoiceFilter::new('pdfOfficialStatus', 'Statut PDF')->setChoices([
                'Aucun' => PdfOfficialStatus::NONE->value,
                'Informatif ORéBUT' => PdfOfficialStatus::GENERATED_INFORMATIVE->value,
                'Validé réglementairement' => PdfOfficialStatus::REGULATORY_VALIDATED->value,
            ]));
    }

    public function configureActions(Actions $actions): Actions
    {
        $previewAction = Action::new('preview', 'Aperçu / contrôle', 'fas fa-eye')
            ->linkToRoute('admin_publication_preview', static fn (ProgrammePublication $pub): array => [
                'id' => (string) $pub->getId(),
            ])
            ->setHtmlAttributes(['target' => '_blank']);

        $downloadZipAction = Action::new('downloadZip', 'ZIP', 'fas fa-file-archive')
            ->linkToCrudAction('downloadZipAction');

        $validateAction = Action::new('validatePublication', 'Valider', 'fas fa-check')
            ->linkToCrudAction('validateAction')
            ->displayIf(static fn (ProgrammePublication $pub): bool => $pub->getStatus() === PublicationStatus::GENERATED);

        $publishAction = Action::new('publishPublication', 'Publier', 'fas fa-upload')
            ->linkToCrudAction('publishAction')
            ->displayIf(static fn (ProgrammePublication $pub): bool => $pub->getStatus() === PublicationStatus::VALIDATED);

        $attachPdfAction = Action::new('attachPdfPublication', 'PDF officiel', 'fas fa-file-pdf')
            ->linkToCrudAction('attachPdfAction');

        $withdrawAction = Action::new('withdrawPublication', 'Retirer', 'fas fa-ban')
            ->linkToCrudAction('withdrawAction')
            ->displayIf(static fn (ProgrammePublication $pub): bool => in_array($pub->getStatus(), [
                PublicationStatus::PUBLISHED,
                PublicationStatus::VALIDATED,
                PublicationStatus::GENERATED,
            ], true));

        $restoreAction = Action::new('restorePublication', 'Restaurer', 'fas fa-undo')
            ->linkToCrudAction('restoreAction')
            ->displayIf(static fn (ProgrammePublication $pub): bool => $pub->getStatus() === PublicationStatus::WITHDRAWN);

        $rebuildAction = Action::new('rebuildPublication', 'Reconstruire', 'fas fa-sync')
            ->linkToCrudAction('rebuildAction');

        $generateGlobalAction = Action::new('generateSnapshot', 'Générer un snapshot', 'fas fa-plus')
            ->linkToCrudAction('generateAction')
            ->createAsGlobalAction()
            ->setCssClass('btn btn-primary');

        $exportBundleGlobalAction = Action::new('exportAllZip', 'Exporter le bundle ZIP complet', 'fas fa-download')
            ->linkToCrudAction('exportAllZipAction')
            ->createAsGlobalAction()
            ->setCssClass('btn btn-success');

        return $actions
            ->disable(Action::NEW, Action::DELETE)
            ->add(Crud::PAGE_INDEX, Action::DETAIL)
            ->add(Crud::PAGE_INDEX, $previewAction)
            ->add(Crud::PAGE_INDEX, $downloadZipAction)
            ->add(Crud::PAGE_INDEX, $validateAction)
            ->add(Crud::PAGE_INDEX, $publishAction)
            ->add(Crud::PAGE_INDEX, $attachPdfAction)
            ->add(Crud::PAGE_INDEX, $withdrawAction)
            ->add(Crud::PAGE_INDEX, $restoreAction)
            ->add(Crud::PAGE_INDEX, $rebuildAction)
            ->add(Crud::PAGE_INDEX, $generateGlobalAction)
            ->add(Crud::PAGE_INDEX, $exportBundleGlobalAction)
            ->add(Crud::PAGE_DETAIL, $previewAction)
            ->add(Crud::PAGE_DETAIL, $downloadZipAction)
            ->add(Crud::PAGE_DETAIL, $validateAction)
            ->add(Crud::PAGE_DETAIL, $publishAction)
            ->add(Crud::PAGE_DETAIL, $attachPdfAction)
            ->add(Crud::PAGE_DETAIL, $withdrawAction)
            ->add(Crud::PAGE_DETAIL, $restoreAction)
            ->add(Crud::PAGE_DETAIL, $rebuildAction);
    }

    public function configureFields(string $pageName): iterable
    {
        return [
            TextField::new('id', 'ID')->hideOnIndex()->hideOnForm(),
            AssociationField::new('departement', 'Spécialité')->hideOnForm(),
            TextField::new('specialiteSlug', 'Slug')->hideOnForm(),
            IntegerField::new('versionAnnee', 'Version PN')->hideOnForm(),
            IntegerField::new('revision', 'Révision')->hideOnForm(),
            ChoiceField::new('status', 'Statut')
                ->setChoices([
                    'En génération' => PublicationStatus::GENERATING,
                    'Générée' => PublicationStatus::GENERATED,
                    'Validée' => PublicationStatus::VALIDATED,
                    'Publiée' => PublicationStatus::PUBLISHED,
                    'Archivée' => PublicationStatus::SUPERSEDED,
                    'Retirée' => PublicationStatus::WITHDRAWN,
                    'Erreur' => PublicationStatus::ERROR,
                ])
                ->renderAsBadges([
                    PublicationStatus::GENERATING->value => 'warning',
                    PublicationStatus::GENERATED->value => 'info',
                    PublicationStatus::VALIDATED->value => 'primary',
                    PublicationStatus::PUBLISHED->value => 'success',
                    PublicationStatus::SUPERSEDED->value => 'secondary',
                    PublicationStatus::WITHDRAWN->value => 'dark',
                    PublicationStatus::ERROR->value => 'danger',
                ])
                ->hideOnForm(),
            BooleanField::new('isCurrentForVersion', 'Active')->renderAsSwitch(false)->hideOnForm(),
            IntegerField::new('firstAcademicYear', '1re rentrée'),
            IntegerField::new('lastAcademicYear', 'Dernière rentrée'),
            TextField::new('regulatoryReference', 'Référence réglementaire'),
            UrlField::new('officialSourceUrl', 'Source officielle')->hideOnIndex(),
            ChoiceField::new('pdfOfficialStatus', 'Statut PDF')
                ->setChoices([
                    'Aucun' => PdfOfficialStatus::NONE,
                    'Informatif ORéBUT' => PdfOfficialStatus::GENERATED_INFORMATIVE,
                    'Validé réglementairement' => PdfOfficialStatus::REGULATORY_VALIDATED,
                ])
                ->hideOnIndex()
                ->hideOnForm(),
            TextField::new('snapshotSha256', 'SHA-256 snapshot')->hideOnIndex()->hideOnForm(),
            TextField::new('manifestSha256', 'SHA-256 manifeste')->hideOnIndex()->hideOnForm(),
            DateTimeField::new('generatedAt', 'Générée le')->hideOnForm(),
            DateTimeField::new('validatedAt', 'Validée le')->hideOnIndex()->hideOnForm(),
            DateTimeField::new('publishedAt', 'Publiée le')->hideOnIndex()->hideOnForm(),
            DateTimeField::new('withdrawnAt', 'Retirée le')->hideOnIndex()->hideOnForm(),
            TextareaField::new('withdrawalReason', 'Motif de retrait')->hideOnIndex()->hideOnForm(),
            TextareaField::new('filesChecksums', 'Empreintes des artefacts')
                ->hideOnIndex()
                ->hideOnForm()
                ->formatValue(static function ($value): string {
                    if (!is_array($value)) {
                        return '';
                    }

                    return (string) json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                }),
        ];
    }

    /**
     * @param AdminContext<ProgrammePublication> $context
     */
    public function generateAction(AdminContext $context): Response
    {
        $this->denyAccessUnlessGranted(PublicationVoter::GENERATE, null);

        $request = $context->getRequest();
        $versions = $this->versionRepository->findBy([], ['annee' => 'DESC', 'id' => 'ASC']);
        usort($versions, static function (Version $a, Version $b): int {
            $sigleCmp = strcmp((string) $a->getDepartement()?->getSigle(), (string) $b->getDepartement()?->getSigle());

            return $sigleCmp !== 0 ? $sigleCmp : (($a->getAnnee() ?? 0) <=> ($b->getAnnee() ?? 0));
        });

        $selectedVersionId = $request->query->getInt('version_id', 0);

        if ($request->isMethod('POST')) {
            $token = (string) $request->request->get('_token', '');
            if (!$this->isCsrfTokenValid('publication_generate', $token)) {
                $this->addFlash('danger', 'Jeton CSRF invalide.');

                return $this->redirectToIndex();
            }

            $versionId = $request->request->getInt('version_id', 0);
            $version = $versionId > 0 ? $this->versionRepository->find($versionId) : null;
            if (!$version instanceof Version) {
                $this->addFlash('danger', 'Version introuvable.');

                return $this->redirectToIndex();
            }

            $rawFormats = $request->request->all('formats');
            $formats = [PublicationFormat::JSON->value];
            foreach ($rawFormats as $fmt) {
                if (is_string($fmt) && !in_array($fmt, $formats, true)) {
                    $formats[] = $fmt;
                }
            }

            $ref = trim((string) $request->request->get('regulatory_reference', ''));
            $sourceUrl = trim((string) $request->request->get('official_source_url', ''));
            $actor = $this->getUser() instanceof User ? $this->getUser() : null;

            $pub = $this->workflowManager->generate(
                version: $version,
                formats: $formats,
                actor: $actor,
                regulatoryReference: $ref !== '' ? $ref : null,
                officialSourceUrl: $sourceUrl !== '' ? $sourceUrl : null,
            );

            $this->addFlash('success', sprintf('Publication %s générée (snapshot %s).', (string) $pub, substr($pub->getSnapshotSha256(), 0, 12)));

            return $this->redirectToIndex();
        }

        $formAction = $this->adminUrlGenerator
            ->setController(self::class)
            ->setAction('generateAction')
            ->generateUrl();

        return $this->render('Admin/publication/generate.html.twig', [
            'versions' => $versions,
            'selected_version_id' => $selectedVersionId,
            'form_action' => $formAction,
            'back_url' => $this->getIndexUrl(),
        ]);
    }

    /**
     * @param AdminContext<ProgrammePublication> $context
     */
    public function attachPdfAction(AdminContext $context): Response
    {
        $pub = $this->resolvePublicationFromContext($context);
        $this->denyAccessUnlessGranted(PublicationVoter::VALIDATE, $pub);

        $request = $context->getRequest();
        if ($request->isMethod('POST')) {
            $token = (string) $request->request->get('_token', '');
            if (!$this->isCsrfTokenValid('publication_attach_pdf_' . (string) $pub->getId(), $token)) {
                $this->addFlash('danger', 'Jeton CSRF invalide.');

                return $this->redirectToIndex();
            }

            $uploadedFile = $request->files->get('pdf_file');
            if (!$uploadedFile instanceof UploadedFile || !$uploadedFile->isValid()) {
                $this->addFlash('danger', 'Aucun fichier PDF valide reçu.');

                return $this->redirectToIndex();
            }

            $statusVal = (string) $request->request->get('official_status', PdfOfficialStatus::REGULATORY_VALIDATED->value);
            $officialStatus = PdfOfficialStatus::tryFrom($statusVal) ?? PdfOfficialStatus::REGULATORY_VALIDATED;

            $tmpDir = sys_get_temp_dir() . '/orebut_pdf_upload_' . bin2hex(random_bytes(5));
            $fs = new Filesystem();
            $fs->mkdir($tmpDir);
            try {
                $moved = $uploadedFile->move($tmpDir, 'upload.pdf');
                $actor = $this->getUser() instanceof User ? $this->getUser() : null;
                $this->workflowManager->attachOfficialPdf($pub, $moved->getPathname(), $officialStatus, $actor);
                $this->addFlash('success', sprintf('PDF associé à %s (statut : %s). Pensez à réexporter le bundle ZIP officiel.', (string) $pub, $officialStatus->value));
            } catch (\Throwable $e) {
                $this->addFlash('danger', 'Impossible d\'associer le PDF : ' . $e->getMessage());
            } finally {
                $fs->remove($tmpDir);
            }

            return $this->redirectToIndex();
        }

        $formAction = $this->adminUrlGenerator
            ->setController(self::class)
            ->setAction('attachPdfAction')
            ->setEntityId((string) $pub->getId())
            ->generateUrl();

        return $this->render('Admin/publication/attach_pdf.html.twig', [
            'publication' => $pub,
            'form_action' => $formAction,
            'back_url' => $this->getIndexUrl(),
        ]);
    }

    /**
     * @param AdminContext<ProgrammePublication> $context
     */
    public function validateAction(AdminContext $context): RedirectResponse
    {
        $pub = $this->resolvePublicationFromContext($context);
        $this->denyAccessUnlessGranted(PublicationVoter::VALIDATE, $pub);

        $actor = $this->getUser() instanceof User ? $this->getUser() : null;
        $this->workflowManager->validate($pub, $actor);
        $this->addFlash('success', sprintf('Publication %s validée.', (string) $pub));

        return $this->redirectToIndex();
    }

    /**
     * @param AdminContext<ProgrammePublication> $context
     */
    public function publishAction(AdminContext $context): RedirectResponse
    {
        $pub = $this->resolvePublicationFromContext($context);
        $this->denyAccessUnlessGranted(PublicationVoter::PUBLISH, $pub);

        $actor = $this->getUser() instanceof User ? $this->getUser() : null;
        $this->workflowManager->publish($pub, $actor);
        $this->addFlash('success', sprintf('Publication %s marquée comme publiée. Pensez à exporter le bundle ZIP officiel.', (string) $pub));

        return $this->redirectToIndex();
    }

    /**
     * @param AdminContext<ProgrammePublication> $context
     */
    public function withdrawAction(AdminContext $context): Response
    {
        $pub = $this->resolvePublicationFromContext($context);
        $this->denyAccessUnlessGranted(PublicationVoter::WITHDRAW, $pub);

        $request = $context->getRequest();
        if ($request->isMethod('POST')) {
            $token = (string) $request->request->get('_token', '');
            if (!$this->isCsrfTokenValid('publication_withdraw_' . (string) $pub->getId(), $token)) {
                $this->addFlash('danger', 'Jeton CSRF invalide.');

                return $this->redirectToIndex();
            }

            $reason = trim((string) $request->request->get('withdrawal_reason', ''));
            if ($reason === '') {
                $reason = 'Retrait administratif depuis EasyAdmin';
            }

            $actor = $this->getUser() instanceof User ? $this->getUser() : null;
            $this->workflowManager->withdraw($pub, $reason, $actor);
            $this->addFlash('warning', sprintf('Publication %s retirée. Pensez à réexporter le bundle ZIP officiel.', (string) $pub));

            return $this->redirectToIndex();
        }

        $formAction = $this->adminUrlGenerator
            ->setController(self::class)
            ->setAction('withdrawAction')
            ->setEntityId((string) $pub->getId())
            ->generateUrl();

        return $this->render('Admin/publication/withdraw.html.twig', [
            'publication' => $pub,
            'form_action' => $formAction,
            'back_url' => $this->getIndexUrl(),
        ]);
    }

    /**
     * @param AdminContext<ProgrammePublication> $context
     */
    public function restoreAction(AdminContext $context): RedirectResponse
    {
        $pub = $this->resolvePublicationFromContext($context);
        $this->denyAccessUnlessGranted(PublicationVoter::PUBLISH, $pub);

        $actor = $this->getUser() instanceof User ? $this->getUser() : null;
        $this->workflowManager->restore($pub, $actor);
        $this->addFlash('success', sprintf('Publication %s restaurée.', (string) $pub));

        return $this->redirectToIndex();
    }

    /**
     * @param AdminContext<ProgrammePublication> $context
     */
    public function rebuildAction(AdminContext $context): RedirectResponse
    {
        $pub = $this->resolvePublicationFromContext($context);
        $this->denyAccessUnlessGranted(PublicationVoter::GENERATE, $pub);

        $actor = $this->getUser() instanceof User ? $this->getUser() : null;
        $this->workflowManager->rebuild($pub, null, $actor);
        $this->addFlash('info', sprintf('Artefacts de %s reconstruits avec succès depuis le snapshot immuable.', (string) $pub));

        return $this->redirectToIndex();
    }

    /**
     * @param AdminContext<ProgrammePublication> $context
     */
    public function downloadZipAction(AdminContext $context): Response
    {
        $pub = $this->resolvePublicationFromContext($context);
        $this->denyAccessUnlessGranted(PublicationVoter::VIEW, $pub);

        $zipPath = $this->workflowManager->getVersionArchivePath($pub);
        if (!is_file($zipPath)) {
            $actor = $this->getUser() instanceof User ? $this->getUser() : null;
            $this->workflowManager->rebuild($pub, null, $actor);
            $zipPath = $this->workflowManager->getVersionArchivePath($pub);
        }

        if (!is_file($zipPath)) {
            $this->addFlash('danger', sprintf('Archive ZIP introuvable pour %s.', (string) $pub));

            return $this->redirectToIndex();
        }

        $response = new BinaryFileResponse($zipPath);
        $response->headers->set('Content-Type', 'application/zip');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
        $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, basename($zipPath));

        return $response;
    }

    public function exportAllZipAction(): Response
    {
        $this->denyAccessUnlessGranted(PublicationVoter::PUBLISH, null);

        try {
            $exportRoot = rtrim($this->exportDir, '/');
            $zipPath = $exportRoot . '/orebut-publications-bundle.zip';
            $report = $this->bundleCoordinator->buildBundle($exportRoot . '/latest', $zipPath);

            if ($report['archive'] === null || !is_file($zipPath)) {
                throw new \RuntimeException('Archive ZIP globale non générée.');
            }

            $response = new BinaryFileResponse($zipPath);
            $response->headers->set('Content-Type', 'application/zip');
            $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
            $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, 'orebut-publications-bundle.zip');

            return $response;
        } catch (\Throwable $e) {
            $this->addFlash('danger', 'Échec de l\'export du bundle ZIP : ' . $e->getMessage());

            return $this->redirectToIndex();
        }
    }

    /**
     * @param AdminContext<ProgrammePublication> $context
     */
    private function resolvePublicationFromContext(AdminContext $context): ProgrammePublication
    {
        $entity = $context->getEntity()->getInstance();
        if (!$entity instanceof ProgrammePublication) {
            throw $this->createNotFoundException('Publication introuvable.');
        }

        return $entity;
    }

    private function getIndexUrl(): string
    {
        return $this->adminUrlGenerator
            ->setController(self::class)
            ->setAction(Action::INDEX)
            ->generateUrl();
    }

    private function redirectToIndex(): RedirectResponse
    {
        return $this->redirect($this->getIndexUrl());
    }
}
