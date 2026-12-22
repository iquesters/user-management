<?php

namespace Iquesters\UserManagement\Http\Controllers;

use Exception;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Iquesters\Foundation\Support\UserModel;
use Iquesters\Foundation\System\Traits\Loggable;
use Iquesters\Organisation\Models\Organisation;
use Iquesters\UserManagement\Support\SecurityActivity;
use Spatie\Permission\Models\Role;
use Iquesters\Foundation\Support\Uid;

class UserController extends Controller
{
    use Loggable;

    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        try {
            static::logDebug('Fetching all users');
            $users = UserModel::query()->with('roles')->get();
            $roles = Role::all();
            static::logDebug('Users fetched successfully', ['count' => $users->count()]);

            return view('usermanagement::users.index', compact('users', 'roles'));
        } catch (Exception $e) {
            static::logError('Error fetching users', ['error' => $e->getMessage()]);

            return redirect()->back()->with('error', 'An error occurred while fetching users.');
        }
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create()
    {
        try {
            static::logDebug('Displaying the user creation form');
            $roles = Role::all();

            return view('usermanagement::users.create', compact('roles'));
        } catch (Exception $e) {
            static::logError('Error displaying user creation form', ['error' => $e->getMessage()]);

            return redirect()->back()->with('error', 'An error occurred while displaying the form.');
        }
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        try {
            static::logDebug('Starting user creation process');
            $validated = $request->validate([
                'name' => ['required', 'string', 'max:255'],
                'email' => ['required', 'string', 'email', 'max:255', 'unique:users'],
                'password' => ['required', 'string', 'min:8', 'confirmed'],
                'roles' => ['required', 'array'],
                'country_code' => ['required', 'regex:/^\+\d{1,4}$/'],
                'mobile' => ['required', 'digits_between:7,15'],
            ]);

            static::logDebug('Validation passed', ['fields' => array_keys($validated)]);

            // Clean and combine phone
            $mobile = preg_replace('/\D/', '', $request->mobile);
            $phone = $request->country_code.$mobile;

            $user = UserModel::query()->create([
                'uid' => Uid::make(),
                'name' => $validated['name'],
                'email' => $validated['email'],
                'password' => Hash::make($validated['password']),
                'phone' => $phone,
            ]);

            static::logInfo('User created successfully', ['id' => $user->id]);

            $user->syncRoles($request->roles);
            SecurityActivity::rolesChanged($user, []);
            static::logDebug('Roles synced for user', ['id' => $user->id, 'roles' => $request->roles]);
            // static::logDebug('organisation_uid', ['organisation_uid' => $request->organisation_uid]);
            // If organisation_uid is provided, add the user to the organisation
            // @todo: get orgUid from route
            // if ($request->has('organisation_uid')) {
            //     $organisation = Organisation::where('uid', $request->organisation_uid)->first();
            // @todo: check if creator user and organisation are in the same organisation

            if ($request->filled('organisation_uid')) {
                $organisation = Organisation::where('uid', $request->organisation_uid)->first();

                if ($organisation) {
                    $user->assignOrganisation($organisation);

                    return redirect()
                        ->route('organisations.users.index', $organisation->uid)
                        ->with('success', 'User created and added to organisation.');
                }
            }

            // Default redirect if no organisation context
            return redirect()->route('users.index') // Make sure you have this route defined
                ->with('success', 'User created successfully.');
        } catch (Exception $e) {
            static::logError('Error creating user', ['error' => $e->getMessage()]);

            return redirect()->back()
                ->withInput()
                ->with('error', 'An error occurred while creating the user.');
        }
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit($user)
    {
        try {
            $user = UserModel::findOrFail($user);
            static::logDebug('Displaying the user edit form', ['id' => $user->id]);
            $roles = Role::all();
            $userRoles = $user->roles->pluck('id')->toArray();

            return view('usermanagement::users.edit', compact('user', 'roles', 'userRoles'));
        } catch (Exception $e) {
            static::logError('Error displaying user edit form', ['error' => $e->getMessage()]);

            return redirect()->back()->with('error', 'An error occurred while displaying the edit form.');
        }
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, $user)
    {
        try {
            $user = UserModel::findOrFail($user);
            static::logDebug('Starting user update process', ['id' => $user->id]);
            $validated = $request->validate([
                'name' => ['required', 'string', 'max:255'],
                'email' => [
                    'required',
                    'string',
                    'email',
                    'max:255',
                    Rule::unique('users')->ignore($user->id),
                ],
                'password' => $request->filled('password') ? ['string', 'min:8', 'confirmed'] : [],
                'roles' => ['required', 'array'],
            ]);

            static::logDebug('Validation passed', ['fields' => array_keys($validated)]);

            $user->name = $validated['name'];
            $user->email = $validated['email'];

            if ($request->filled('password')) {
                $user->password = Hash::make($validated['password']);
            }

            $user->save();
            static::logInfo('User updated successfully', ['id' => $user->id]);

            $rolesBefore = SecurityActivity::roleIds($user);
            $user->syncRoles($request->roles);
            SecurityActivity::rolesChanged($user, $rolesBefore);
            static::logDebug('Roles synced for user', ['id' => $user->id, 'roles' => $request->roles]);

            return redirect()->route('users.index')
                ->with('success', 'User updated successfully.');
        } catch (Exception $e) {
            static::logError('Error updating user', ['error' => $e->getMessage()]);

            return redirect()->back()->with('error', 'An error occurred while updating the user.');
        }
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy($user)
    {
        try {
            $user = UserModel::findOrFail($user);
            static::logDebug('Starting user deletion process', ['id' => $user->id]);

            // Prevent deleting yourself
            if ($user->id === Auth::user()->id) {
                static::logWarning('User attempted to delete themselves', ['id' => $user->id]);

                return redirect()->route('users.index')
                    ->with('error', 'You cannot delete yourself.');
            }

            $user->update(['status' => 'deleted']);
            static::logInfo('User deleted successfully', ['id' => $user->id]);

            return redirect()->route('users.index')
                ->with('success', 'User deleted successfully.');
        } catch (Exception $e) {
            static::logError('Error deleting user', ['error' => $e->getMessage()]);

            return redirect()->back()->with('error', 'An error occurred while deleting the user.');
        }
    }
}
