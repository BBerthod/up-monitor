<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StoreUserRequest;
use App\Http\Requests\Admin\UpdateUserRequest;
use App\Models\Team;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Inertia\Inertia;
use Inertia\Response;

class UserController extends Controller
{
    public function index(Request $request): Response
    {
        // Only super admins see across teams; an admin manages their own team.
        $users = User::with('team')
            ->unless($request->user()->isSuperAdmin(), fn ($q) => $q->where('team_id', $request->user()->team_id))
            ->paginate(15)
            ->through(fn (User $user) => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'role' => $user->role->value,
                'created_at' => $user->created_at,
                'team' => $user->team,
            ]);

        return Inertia::render('Admin/Users/Index', [
            'users' => $users,
        ]);
    }

    public function create(): Response
    {
        return Inertia::render('Admin/Users/Create', [
            'assignableRoles' => $this->getAssignableRoles(),
        ]);
    }

    public function store(StoreUserRequest $request): RedirectResponse
    {
        $validated = $request->validated();
        $actor = $request->user();

        // An admin adds people to their own team: without one there is nowhere to add them.
        abort_if(! $actor->isSuperAdmin() && $actor->team === null, 403);

        DB::transaction(function () use ($validated, $actor) {
            // A super admin provisions a new tenant; an admin adds people to their own team.
            $team = $actor->isSuperAdmin()
                ? Team::create(['name' => $validated['name']."'s Team"])
                : $actor->team;

            $user = User::create([
                'name' => $validated['name'],
                'email' => $validated['email'],
                'password' => Hash::make($validated['password']),
                'team_id' => $team->id,
            ]);

            $user->role = $validated['role'] ?? UserRole::MEMBER->value;
            $user->save();
        });

        return redirect()->route('admin.users.index')->with('success', 'User created successfully.');
    }

    public function edit(Request $request, User $user): Response
    {
        $actor = $request->user();
        $this->ensureSameTeam($actor, $user);
        $canChangeRole = $actor->id !== $user->id && $actor->role->level() > $user->role->level();

        return Inertia::render('Admin/Users/Edit', [
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'role' => $user->role->value,
                'team' => $user->team,
            ],
            'assignableRoles' => $this->getAssignableRoles(),
            'canChangeRole' => $canChangeRole,
        ]);
    }

    public function update(UpdateUserRequest $request, User $user): RedirectResponse
    {
        $validated = $request->validated();
        $actor = $request->user();

        $user->name = $validated['name'];
        $user->email = $validated['email'];

        if (! empty($validated['password'])) {
            $user->password = Hash::make($validated['password']);
        }

        $canChangeRole = $actor->id !== $user->id && $actor->role->level() > $user->role->level();
        if ($canChangeRole && ! empty($validated['role'])) {
            $user->role = $validated['role'];
        }

        $user->save();

        if ($actor->is($user)) {
            // The session keeps the hash of this instance: a stale one would log the admin out.
            Auth::setUser($user);
        }

        return redirect()->route('admin.users.index')->with('success', 'User updated successfully.');
    }

    public function destroy(Request $request, User $user): RedirectResponse
    {
        $actor = $request->user();
        $this->ensureSameTeam($actor, $user);

        if ($user->id === $actor->id) {
            return redirect()->route('admin.users.index')->with('error', 'You cannot delete your own account.');
        }

        if ($user->role->level() >= $actor->role->level()) {
            return redirect()->route('admin.users.index')->with('error', 'You cannot delete a user with an equal or higher role.');
        }

        $teamId = $user->team_id;

        $user->delete();

        if ($teamId && User::where('team_id', $teamId)->doesntExist()) {
            Team::where('id', $teamId)->delete();
        }

        return redirect()->route('admin.users.index')->with('success', 'User deleted successfully.');
    }

    /** Non-super-admins cannot reach users of other teams (404, so existence is not revealed). */
    private function ensureSameTeam(User $actor, User $target): void
    {
        abort_unless($actor->isSuperAdmin() || $target->team_id === $actor->team_id, 404);
    }

    private function getAssignableRoles(): array
    {
        return array_map(
            fn (UserRole $role) => ['value' => $role->value, 'label' => $role->label()],
            auth()->user()->role->assignableRoles(),
        );
    }
}
