<?php

namespace App\Repositories\User;

use App\Models\User;
use App\Support\FuzzyMatcher;
use App\Repositories\Base\BaseRepository;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

class UserRepository extends BaseRepository
{
    public function __construct(User $model)
    {
        parent::__construct($model);
    }

    public function paginate(
        int $perPage = 10
    ): LengthAwarePaginator {
        $perPage = in_array((int) request()->query('per_page', $perPage), [10, 20, 50, 100], true)
            ? (int) request()->query('per_page', $perPage) : $perPage;
        $sortBy = in_array(request()->query('sort_by'), ['id', 'name', 'username', 'phone'], true)
            ? request()->query('sort_by') : 'created_at';
        $sortOrder = request()->query('sort_order') === 'asc' ? 'asc' : 'desc';

        return $this->model
            ->query()

            ->with('roles')

            ->when(
                request('search'),
                function ($query): void {
                    $query->where(function ($match): void {
                        FuzzyMatcher::applyTokens($match, (string) request('search'), ['name', 'username', 'phone', 'email']);
                    });
                }
            )

            ->when(
                is_string(request('role')) && request('role') !== '',
                fn ($query) => $query->whereHas(
                    'roles',
                    fn ($roleQuery) => $roleQuery->where('name', request('role'))
                )
            )

            ->orderBy($sortBy, $sortOrder)

            ->paginate($perPage)

            ->withQueryString();
    }
}
