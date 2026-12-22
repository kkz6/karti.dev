<?php

declare(strict_types=1);

namespace Modules\Auth\Interfaces;

use Modules\Auth\Models\User;
use Modules\Shared\Repositories\Base\Contracts\QueryableRepositoryInterface;

/**
 * @extends QueryableRepositoryInterface<User>
 */
interface UserRepositoryInterface extends QueryableRepositoryInterface
{
    public function updateByModel(User $user, array $data): User;
}
