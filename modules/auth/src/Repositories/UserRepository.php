<?php

declare(strict_types=1);

namespace Modules\Auth\Repositories;

use Modules\Auth\Interfaces\UserRepositoryInterface;
use Modules\Auth\Models\User;
use Modules\Shared\Repositories\Base\Concretes\QueryableRepository;

/**
 * @extends QueryableRepository<User>
 */
class UserRepository extends QueryableRepository implements UserRepositoryInterface
{
    public function getModelClass(): string
    {
        return User::class;
    }

    public function updateByModel(User $user, array $data): User
    {
        $user->update($data);

        return $user->refresh();
    }
}
