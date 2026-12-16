<?php

declare(strict_types=1);

namespace App\Tests\Security\Voter;

use App\Entity\Tournament;
use App\Entity\User;
use App\Security\Voter\TournamentVoter;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManagerInterface;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;

#[TestDox('Права доступа к турниру (TournamentVoter)')]
final class TournamentVoterTest extends TestCase
{
    private function setEntityId(object $entity, int $id): void
    {
        $ref = new \ReflectionProperty($entity, 'id');
        $ref->setValue($entity, $id);
    }

    private function makeUser(int $id, string $username): User
    {
        $user = new User();
        $user->setUsername($username);
        $user->setDiscordId((string) (100000 + $id));
        $this->setEntityId($user, $id);
        return $user;
    }

    private function makeToken(?User $user): TokenInterface
    {
        $token = $this->createStub(TokenInterface::class);
        $token->method('getUser')->willReturn($user);
        return $token;
    }

    /**
     * @param list<string> $grantedRoles
     */
    private function makeVoter(array $grantedRoles = []): TournamentVoter
    {
        $adm = $this->createStub(AccessDecisionManagerInterface::class);
        $adm->method('decide')->willReturnCallback(
            static fn (TokenInterface $token, array $attributes): bool => count(array_intersect($attributes, $grantedRoles)) > 0
        );

        return new TournamentVoter($adm);
    }

    #[TestDox('Воздерживается на чужих атрибутах или сущностях и запрещает доступ анонимам')]
    public function testAbstainsOnUnsupportedAttributeOrSubjectAndDeniesAnonymous(): void
    {
        $voter = $this->makeVoter(['ROLE_OWNER']);
        $tournament = new Tournament();
        $anonToken = $this->makeToken(null);

        self::assertSame(
            VoterInterface::ACCESS_ABSTAIN,
            $voter->vote($anonToken, $tournament, ['UNKNOWN_ATTR'])
        );
        self::assertSame(
            VoterInterface::ACCESS_ABSTAIN,
            $voter->vote($anonToken, new \stdClass(), [TournamentVoter::MANAGE])
        );
        self::assertSame(
            VoterInterface::ACCESS_DENIED,
            $voter->vote($anonToken, $tournament, [TournamentVoter::MANAGE])
        );
    }

    #[TestDox('Владелец и глобальный админ могут управлять и удалять любой турнир')]
    public function testOwnerAndAdminCanManageAndDeleteAnyTournament(): void
    {
        $creator = $this->makeUser(1, 'Creator');
        $strangerAdmin = $this->makeUser(2, 'AdminUser');
        $strangerOwner = $this->makeUser(3, 'OwnerUser');

        $tournament = new Tournament();
        $tournament->setCreatedBy($creator);

        $ownerVoter = $this->makeVoter(['ROLE_OWNER']);
        $ownerToken = $this->makeToken($strangerOwner);
        self::assertSame(VoterInterface::ACCESS_GRANTED, $ownerVoter->vote($ownerToken, $tournament, [TournamentVoter::MANAGE]));
        self::assertSame(VoterInterface::ACCESS_GRANTED, $ownerVoter->vote($ownerToken, $tournament, [TournamentVoter::DELETE]));

        $adminVoter = $this->makeVoter(['ROLE_ADMIN']);
        $adminToken = $this->makeToken($strangerAdmin);
        self::assertSame(VoterInterface::ACCESS_GRANTED, $adminVoter->vote($adminToken, $tournament, [TournamentVoter::MANAGE]));
        self::assertSame(VoterInterface::ACCESS_GRANTED, $adminVoter->vote($adminToken, $tournament, [TournamentVoter::DELETE]));
    }

    #[TestDox('Создатель имеет полные права, соорганизатор — только управление, игрок — отказ')]
    public function testCreatorCoOrganizerAndRegularPlayerPermissions(): void
    {
        $creator = $this->makeUser(10, 'Organizer');
        $coOrganizer = $this->makeUser(20, 'CoOrg');
        $regularPlayer = $this->makeUser(30, 'Player');

        $tournament = new Tournament();
        $tournament->setCreatedBy($creator);
        if (method_exists($tournament, 'addCoOrganizer')) {
            $tournament->addCoOrganizer($coOrganizer);
        }

        $voter = $this->makeVoter([]);

        // Создатель турнира может и управлять, и удалять
        $creatorToken = $this->makeToken($creator);
        self::assertSame(VoterInterface::ACCESS_GRANTED, $voter->vote($creatorToken, $tournament, [TournamentVoter::MANAGE]));
        self::assertSame(VoterInterface::ACCESS_GRANTED, $voter->vote($creatorToken, $tournament, [TournamentVoter::DELETE]));

        // Соорганизатор может управлять турниром, но не может его удалить
        $coOrgToken = $this->makeToken($coOrganizer);
        self::assertSame(VoterInterface::ACCESS_GRANTED, $voter->vote($coOrgToken, $tournament, [TournamentVoter::MANAGE]));
        self::assertSame(VoterInterface::ACCESS_DENIED, $voter->vote($coOrgToken, $tournament, [TournamentVoter::DELETE]));

        // Обычный игрок не имеет ни одного из этих прав
        $playerToken = $this->makeToken($regularPlayer);
        self::assertSame(VoterInterface::ACCESS_DENIED, $voter->vote($playerToken, $tournament, [TournamentVoter::MANAGE]));
        self::assertSame(VoterInterface::ACCESS_DENIED, $voter->vote($playerToken, $tournament, [TournamentVoter::DELETE]));
    }
}
