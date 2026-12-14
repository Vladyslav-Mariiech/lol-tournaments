<?php

declare(strict_types=1);

namespace App\Security\Voter;

use App\Entity\Tournament;
use App\Entity\User;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManagerInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * @extends Voter<string, Tournament>
 */
final class TournamentVoter extends Voter
{
    public const MANAGE = 'TOURNAMENT_MANAGE';
    public const DELETE = 'TOURNAMENT_DELETE';

    public function __construct(
        private readonly AccessDecisionManagerInterface $accessDecisionManager,
    ) {}

    protected function supports(string $attribute, mixed $subject): bool
    {
        return in_array($attribute, [self::MANAGE, self::DELETE], true)
            && $subject instanceof Tournament;
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token): bool
    {
        $user = $token->getUser();
        if (!$user instanceof User) {
            return false;
        }

        if ($this->accessDecisionManager->decide($token, ['ROLE_OWNER'])) {
            return true;
        }

        if ($attribute === self::DELETE) {
            if ($this->accessDecisionManager->decide($token, ['ROLE_ADMIN'])) {
                return true;
            }

            return $subject->getCreatedBy()?->getId() !== null
                && $subject->getCreatedBy()?->getId() === $user->getId();
        }

        if ($attribute === self::MANAGE) {
            if ($this->accessDecisionManager->decide($token, ['ROLE_ADMIN'])) {
                return true;
            }

            return $subject->isOrganizerOrCoOrganizer($user);
        }

        return false;
    }
}
