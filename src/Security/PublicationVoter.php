<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\Publication\ProgrammePublication;
use App\Entity\User;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * Contrôle l'accès au module de publication ouverte.
 * Seuls `ROLE_GT` et `ROLE_ADMIN` peuvent consulter, générer, valider, publier ou retirer des publications.
 *
 * @extends Voter<string, ?ProgrammePublication>
 */
final class PublicationVoter extends Voter
{
    public const string VIEW = 'PUBLICATION_VIEW';
    public const string GENERATE = 'PUBLICATION_GENERATE';
    public const string VALIDATE = 'PUBLICATION_VALIDATE';
    public const string PUBLISH = 'PUBLICATION_PUBLISH';
    public const string WITHDRAW = 'PUBLICATION_WITHDRAW';

    private const array SUPPORTED_ATTRIBUTES = [
        self::VIEW,
        self::GENERATE,
        self::VALIDATE,
        self::PUBLISH,
        self::WITHDRAW,
    ];

    protected function supports(string $attribute, mixed $subject): bool
    {
        if (!in_array($attribute, self::SUPPORTED_ATTRIBUTES, true)) {
            return false;
        }

        return $subject === null || $subject instanceof ProgrammePublication;
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $user = $token->getUser();
        if (!$user instanceof User) {
            return false;
        }

        $roles = $user->getRoles();

        return in_array('ROLE_ADMIN', $roles, true) || in_array('ROLE_GT', $roles, true);
    }
}
