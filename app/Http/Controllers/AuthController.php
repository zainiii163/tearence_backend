<?php

namespace App\Http\Controllers;

use App\Helpers\MailHelper;
use App\Http\Controllers\APIController;
use App\Models\User;
use App\Services\ReferralService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator as FacadesValidator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rules\Password;
use App\Helpers\StringHelper;
use App\Helpers\OtpHelper;
use App\Models\Customer;
use App\Models\CustomerBusiness;
use App\Models\Category;
use App\Services\LoginAuditService;
use App\Services\OnboardingPromoCreditService;
use App\Services\VerificationService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Stevebauman\Location\Facades\Location;
use Tymon\JWTAuth\Facades\JWTAuth;

class AuthController extends APIController
{
    /** Customer columns left out of GET /auth/user-profile. */
    private const PROFILE_HIDDEN_FIELDS = [
        'access_token', 'ip_address', 'ip_location', 'ip_latlng', 'is_super_admin',
        'stripe_account_id', 'kyc_documents', 'affiliated_members',
    ];

    /**
     * Create a new AuthController instance.
     *
     * @return void
     */
    public function __construct()
    {
        // $this->middleware('auth:api', [
        //     'except' => [
        //         'register',
        //         'login',
        //         'forgot-password',
        //         'generate-otp',
        //         'validate-otp',
        //     ]
        // ]);
    }

    /**
     * @OA\Post(
     * path="/v1/auth/login",
     *   tags={"Auth"},
     *   summary="Login user",
     *     @OA\RequestBody(
     *         @OA\MediaType(
     *             mediaType="application/json",
     *             @OA\Schema(
     *                 @OA\Property(
     *                     property="email",
     *                     type="string"
     *                 ),
     *                 @OA\Property(
     *                     property="password",
     *                     type="string"
     *                 ),
     *                 example={"email": "string", "password": "string"}
     *             )
     *         )
     *     ),
     *   @OA\Response(
     *      response=200,
     *      description="OK",
     *         @OA\JsonContent(
     *              @OA\Property(property="status", type="string", format="string"),
     *              @OA\Property(property="message", type="string", format="string"),
     *              @OA\Property(property="data", type="object",
     *                  @OA\Property(property="access_token", type="string", format="string"),
     *                  @OA\Property(property="token_type", type="string", format="string"),
     *                  @OA\Property(property="expires_in", type="integer", format="integer"),
     *              ),
     *          ),
     *   ),
     *   @OA\Response(
     *      response=400,
     *      description="Bad Request",
     *      @OA\JsonContent(ref="#/components/schemas/ErrorResource")
     *   ),
     *   @OA\Response(
     *      response=403,
     *      description="Forbidden",
     *      @OA\JsonContent(ref="#/components/schemas/ErrorResource")
     *   ),
     *   @OA\Response(
     *      response=404,
     *      description="Not Found",
     *      @OA\JsonContent(ref="#/components/schemas/ErrorResource")
     *   )
     *)
     **/
    public function login()
    {
        $credentials = request(['email', 'password']);
        $email = $credentials['email'];
        $password = $credentials['password'];
        // valid credential
        $validator = FacadesValidator::make($credentials, [
            'email' => 'required|email',
            'password' => 'required|string|min:6',
        ]);

        // send failed response if request is not valid
        if ($validator->fails()) {
            return $this->errorResponse($validator->errors()->first(), Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        // check user is exists or not by email
        $check_user = Customer::where('email', request()->email);
        if (!$check_user->exists()) {
            // B15: no *active* account. If a soft-deleted one exists for this
            // email (and it was not re-registered as a fresh active account),
            // say so distinctly so the app can show "This account is deleted."
            // on any device — otherwise fall through to the generic message.
            if (Customer::onlyTrashed()->where('email', request()->email)->exists()) {
                app(LoginAuditService::class)->recordCustomerFailure(
                    (string) request()->email,
                    'account_deleted',
                    'api'
                );
                // `code` lets the app map this to a typed failure regardless of
                // the human message/locale (B15 mobile switch).
                return response()->json([
                    'status' => 'Error',
                    'code' => 'ACCOUNT_DELETED',
                    'message' => 'This account is deleted.',
                    'data' => null,
                ], Response::HTTP_FORBIDDEN);
            }

            app(LoginAuditService::class)->recordCustomerFailure(
                (string) request()->email,
                'user_not_found',
                'api'
            );
            return $this->errorResponse('Data not found.', Response::HTTP_NOT_FOUND);
        }

        // check user password needsRehash or not
        $user = $check_user->first();
        if (Hash::needsRehash($user->password_hash)) {
            $old_password = sha1($password);
            if ($user->password_hash == $old_password) {
                // update password with new password using bcrypt
                $user->password_hash = bcrypt($password);
                $user->save();
            }
        }

        // get token from user email & password
        if (!$token = auth('api')->attempt(['email' => $email, 'password' => $password])) {
            app(LoginAuditService::class)->recordCustomerFailure(
                (string) $email,
                'invalid_credentials',
                'api'
            );
            return $this->errorResponse('There was a problem logging in. Check your email and password or create an account.', Response::HTTP_UNAUTHORIZED);
        }

        $authed = auth('api')->user();
        if ($authed && ! empty($authed->is_restricted)) {
            auth('api')->logout();
            app(LoginAuditService::class)->recordCustomerFailure((string) $email, 'account_restricted', 'api');

            return response()->json([
                'status' => 'Error',
                'code' => 'ACCOUNT_RESTRICTED',
                'message' => 'Your account has been restricted. Please contact support.',
                'data' => null,
            ], Response::HTTP_FORBIDDEN);
        }
        if ($authed && $authed->two_factor_confirmed_at) {
            auth('api')->logout();
            $pending = \App\Http\Controllers\Api\TwoFactorController::createPendingLogin($authed);
            app(LoginAuditService::class)->record([
                'guard' => 'api',
                'actor_type' => 'customer',
                'actor_id' => $authed->customer_id,
                'email' => $authed->email,
                'successful' => false,
                'event' => '2fa_pending',
                'is_admin_backend' => false,
            ]);

            return $this->successResponse([
                'requires_2fa' => true,
                'pending_token' => $pending,
            ], 'Two-factor authentication required', Response::HTTP_OK);
        }

        app(LoginAuditService::class)->recordCustomerSuccess(
            (string) $authed->email,
            $authed->customer_id,
            'api'
        );

        $response = [
            'access_token' => $token,
            'token_type' => 'bearer',
            'expires_in' => auth('api')->factory()->getTTL() * 60,
            'requires_2fa' => false,
        ];

        return $this->successResponse($response, 'Login success', Response::HTTP_OK);
    }

    /**
     * JWT-based login for frontend applications
     */
    public function webLogin(Request $request)
    {
        try {
            $credentials = $request->validate([
                'email' => ['required', 'email'],
                'password' => ['required'],
            ]);

            // Attempt JWT authentication using the configured api guard
            if (!$token = auth('api')->attempt($credentials)) {
                // B15: if the failure is because the only account for this email
                // is soft-deleted (no active one exists), say so distinctly.
                $hasActive = Customer::where('email', $credentials['email'])->exists();
                $isDeleted = ! $hasActive
                    && Customer::onlyTrashed()->where('email', $credentials['email'])->exists();
                if ($isDeleted) {
                    app(LoginAuditService::class)->recordCustomerFailure(
                        (string) $credentials['email'],
                        'account_deleted',
                        'api'
                    );

                    return response()->json([
                        'success' => false,
                        'code' => 'ACCOUNT_DELETED',
                        'message' => 'This account is deleted.',
                    ], 403);
                }

                app(LoginAuditService::class)->recordCustomerFailure(
                    (string) $credentials['email'],
                    'invalid_credentials',
                    'api'
                );

                return response()->json([
                    'success' => false,
                    'message' => 'The provided credentials do not match our records.'
                ], 401);
            }

            $user = auth('api')->user();

            if ($user && $user->two_factor_confirmed_at) {
                auth('api')->logout();
                $pending = \App\Http\Controllers\Api\TwoFactorController::createPendingLogin($user);
                app(LoginAuditService::class)->record([
                    'guard' => 'api',
                    'actor_type' => 'customer',
                    'actor_id' => $user->customer_id,
                    'email' => $user->email,
                    'successful' => false,
                    'event' => '2fa_pending',
                    'is_admin_backend' => false,
                ]);

                return response()->json([
                    'success' => true,
                    'message' => 'Two-factor authentication required',
                    'data' => [
                        'requires_2fa' => true,
                        'pending_token' => $pending,
                    ],
                ]);
            }

            app(LoginAuditService::class)->recordCustomerSuccess(
                (string) $user->email,
                $user->customer_id,
                'api'
            );

            return response()->json([
                'success' => true,
                'message' => 'Login successful',
                'data' => [
                    'access_token' => $token,
                    'token_type' => 'bearer',
                    'expires_in' => auth('api')->factory()->getTTL() * 60,
                    'requires_2fa' => false,
                    'user' => [
                        'id' => $user->customer_id,
                        'customer_id' => $user->customer_id,
                        'name' => $user->first_name . ' ' . $user->last_name,
                        'email' => $user->email,
                        'first_name' => $user->first_name,
                        'last_name' => $user->last_name,
                        'user_type' => $user->user_type ?? 'basic',
                        'email_verified_at' => $user->email_verified_at,
                        'email_verified' => ! empty($user->email_verified_at),
                        'phone_verified_at' => $user->phone_verified_at ?? null,
                        'phone_verified' => ! empty($user->phone_verified_at),
                        'two_factor_enabled' => false,
                    ]
                ]
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Login failed: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * JWT-based logout for frontend applications
     */
    public function webLogout(Request $request)
    {
        JWTAuth::invalidate(JWTAuth::getToken());
        
        return response()->json([
            'success' => true,
            'message' => 'Logged out successfully'
        ]);
    }

    /**
     * Check JWT authentication status for frontend
     */
    public function webCheck(Request $request)
    {
        try {
            if (!$user = JWTAuth::parseToken()->authenticate()) {
                return response()->json([
                    'success' => true,
                    'authenticated' => false
                ]);
            }

            return response()->json([
                'success' => true,
                'authenticated' => true,
                'user' => [
                    'id' => $user->user_id,
                    'name' => trim($user->first_name . ' ' . $user->last_name),
                    'email' => $user->email,
                    'first_name' => $user->first_name,
                    'last_name' => $user->last_name,
                    'needs_kyc' => ($user->kyc_status ?? 'pending') !== 'verified',
                    'kyc_verified' => ($user->kyc_status ?? '') === 'verified',
                ]
            ]);
        } catch (\Tymon\JWTAuth\Exceptions\TokenExpiredException $e) {
            return response()->json([
                'success' => true,
                'authenticated' => false,
                'message' => 'Token expired'
            ]);
        } catch (\Tymon\JWTAuth\Exceptions\TokenInvalidException $e) {
            return response()->json([
                'success' => true,
                'authenticated' => false,
                'message' => 'Token invalid'
            ]);
        } catch (\Tymon\JWTAuth\Exceptions\JWTException $e) {
            return response()->json([
                'success' => true,
                'authenticated' => false,
                'message' => 'Token not provided'
            ]);
        } catch (\Throwable $e) {
            Log::error('webCheck failed: ' . $e->getMessage());

            return response()->json([
                'success' => true,
                'authenticated' => false,
                'message' => 'Auth check failed',
            ]);
        }
    }

    /**
     * @OA\Post(
     * path="/v1/auth/login-admin",
     *   tags={"Auth"},
     *   summary="Login admin",
     *     @OA\RequestBody(
     *         @OA\MediaType(
     *             mediaType="application/json",
     *             @OA\Schema(
     *                 @OA\Property(
     *                     property="email",
     *                     type="string"
     *                 ),
     *                 @OA\Property(
     *                     property="password",
     *                     type="string"
     *                 ),
     *                 example={"email": "string", "password": "string"}
     *             )
     *         )
     *     ),
     *   @OA\Response(
     *      response=200,
     *      description="OK",
     *         @OA\JsonContent(
     *              @OA\Property(property="status", type="string", format="string"),
     *              @OA\Property(property="message", type="string", format="string"),
     *              @OA\Property(property="data", type="object",
     *                  @OA\Property(property="access_token", type="string", format="string"),
     *                  @OA\Property(property="token_type", type="string", format="string"),
     *                  @OA\Property(property="expires_in", type="integer", format="integer"),
     *              ),
     *          ),
     *   ),
     *   @OA\Response(
     *      response=400,
     *      description="Bad Request",
     *      @OA\JsonContent(ref="#/components/schemas/ErrorResource")
     *   ),
     *   @OA\Response(
     *      response=403,
     *      description="Forbidden",
     *      @OA\JsonContent(ref="#/components/schemas/ErrorResource")
     *   ),
     *   @OA\Response(
     *      response=404,
     *      description="Not Found",
     *      @OA\JsonContent(ref="#/components/schemas/ErrorResource")
     *   )
     *)
     **/
    public function loginAdmin()
    {
        $credentials = request(['email', 'password']);
        $password = $credentials['password'];
        // valid credential
        $validator = FacadesValidator::make($credentials, [
            'email' => 'required|email',
            'password' => 'required|string|min:6',
        ]);

        // send failed response if request is not valid
        if ($validator->fails()) {
            return $this->errorResponse($validator->errors()->first(), RESPONSE::HTTP_UNPROCESSABLE_ENTITY);
        }

        // check user is exists or not by email
        $check_user = User::where('email', request()->email);
        if (!$check_user->exists()) {
            app(LoginAuditService::class)->recordAdminFailure(
                (string) request()->email,
                'user_not_found',
                'admin'
            );
            return $this->errorResponse('Data not found.', RESPONSE::HTTP_NOT_FOUND);
        }

        // check user password needsRehash or not
        $user = $check_user->first();
        if (! $user->isAdmin()) {
            app(LoginAuditService::class)->recordAdminFailure(
                (string) request()->email,
                'not_authorized',
                'admin'
            );
            return $this->errorResponse('Admin privileges required.', RESPONSE::HTTP_FORBIDDEN);
        }
        if (Hash::needsRehash($user->password)) {
            $old_password = sha1($password);
            if ($user->password == $old_password) {
                // update password with new password using bcrypt
                $user->password = bcrypt($password);
                $user->save();
            }
        }

        // get token from user email & password
        if (!$token = auth('admin')->attempt($validator->validated())) {
            app(LoginAuditService::class)->recordAdminFailure(
                (string) request()->email,
                'invalid_credentials',
                'admin'
            );
            return $this->errorResponse('There was a problem logging in. Check your email and password or create an account.', RESPONSE::HTTP_UNAUTHORIZED);
        }

        $adminUser = auth('admin')->user();
        app(LoginAuditService::class)->recordAdminSuccess(
            (string) ($adminUser->email ?? request()->email),
            $adminUser->user_id ?? null,
            'admin'
        );

        $response = [
            'access_token' => $token,
            'token_type' => 'bearer',
            'expires_in' => auth('api')->factory()->getTTL() * 60
        ];

        return $this->successResponse($response, 'Login success', Response::HTTP_OK);
    }

    /**
     * @OA\Get(
     *      path="/v1/auth/logout",
     *      tags={"Auth"},
     *      summary="Logout user",
     *      description="Logout user",
     *      security={
     *         {"bearerAuth": {}}
     *      },
     *      @OA\Response(
     *          response=200,
     *          description="OK",
     *          @OA\JsonContent(
     *              @OA\Property(property="status", type="string", format="string"),
     *              @OA\Property(property="message", type="string", format="string"),
     *              @OA\Property(property="data", type="object"),
     *          ),
     *      ),
     *      @OA\Response(
     *          response=401,
     *          description="Unauthenticated",
     *          @OA\JsonContent(ref="#/components/schemas/ErrorResource")
     *      ),
     *      @OA\Response(
     *          response=403,
     *          description="Forbidden",
     *          @OA\JsonContent(ref="#/components/schemas/ErrorResource")
     *      ),
     *      @OA\Response(
     *          response=400,
     *          description="Bad Request",
     *          @OA\JsonContent(ref="#/components/schemas/ErrorResource")
     *      ),
     *      @OA\Response(
     *          response=404,
     *          description="Not Found",
     *          @OA\JsonContent(ref="#/components/schemas/ErrorResource")
     *      ),
     *  )
     */
    public function logout()
    {
        auth('api')->logout();
        return $this->successResponse('', 'User successfully signed out', Response::HTTP_OK);
    }

    /**
     * @OA\Get(
     *      path="/v1/auth/refresh",
     *      tags={"Auth"},
     *      summary="Refresh token user",
     *      description="Refresh token user",
     *      security={
     *         {"bearerAuth": {}}
     *      },
     *      @OA\Response(
     *          response=200,
     *          description="OK",
     *          @OA\JsonContent(
     *              @OA\Property(property="status", type="string", format="string"),
     *              @OA\Property(property="message", type="string", format="string"),
     *              @OA\Property(property="data", type="object",
     *                  @OA\Property(property="access_token", type="string", format="string"),
     *                  @OA\Property(property="token_type", type="string", format="string"),
     *                  @OA\Property(property="expires_in", type="integer", format="integer"),
     *                  @OA\Property(property="user", type="object", ref="#/components/schemas/UserResource"),
     *              ),
     *          ),
     *      ),
     *      @OA\Response(
     *          response=401,
     *          description="Unauthenticated",
     *          @OA\JsonContent(ref="#/components/schemas/ErrorResource")
     *      ),
     *      @OA\Response(
     *          response=403,
     *          description="Forbidden",
     *          @OA\JsonContent(ref="#/components/schemas/ErrorResource")
     *      ),
     *      @OA\Response(
     *          response=400,
     *          description="Bad Request",
     *          @OA\JsonContent(ref="#/components/schemas/ErrorResource")
     *      ),
     *      @OA\Response(
     *          response=404,
     *          description="Not Found",
     *          @OA\JsonContent(ref="#/components/schemas/ErrorResource")
     *      ),
     *  )
     */
    public function refresh()
    {
        try {
            // Parse token from request - this works with expired tokens within refresh window
            $newToken = JWTAuth::parseToken()->refresh();
            
            // Get the authenticated user with the new token
            JWTAuth::setToken($newToken);
            $user = JWTAuth::toUser($newToken);
            if ($user && ! empty($user->is_restricted)) {
                JWTAuth::invalidate($newToken);

                return $this->errorResponse('Your account has been restricted.', Response::HTTP_FORBIDDEN);
            }
            
            $response = [
                'access_token' => $newToken,
                'token_type' => 'bearer',
                'expires_in' => config('jwt.ttl') * 60,
                'user' => $user
            ];
            
            return $this->successResponse($response, 'Token refreshed successfully', Response::HTTP_OK);
        } catch (\Tymon\JWTAuth\Exceptions\TokenExpiredException $e) {
            return $this->errorResponse('Token has expired and can no longer be refreshed', Response::HTTP_UNAUTHORIZED);
        } catch (\Tymon\JWTAuth\Exceptions\TokenInvalidException $e) {
            return $this->errorResponse('Token is invalid', Response::HTTP_UNAUTHORIZED);
        } catch (\Tymon\JWTAuth\Exceptions\JWTException $e) {
            return $this->errorResponse('Token error: ' . $e->getMessage(), Response::HTTP_UNAUTHORIZED);
        } catch (\Exception $e) {
            return $this->errorResponse('Token refresh failed: ' . $e->getMessage(), Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * @OA\Get(
     *      path="/v1/auth/user-profile",
     *      tags={"Auth"},
     *      summary="Get details of user",
     *      description="Returns details of user",
     *      security={
     *         {"bearerAuth": {}}
     *      },
     *      @OA\Response(
     *          response=200,
     *          description="OK",
     *          @OA\JsonContent(
     *              @OA\Property(property="status", type="string", format="string"),
     *              @OA\Property(property="message", type="string", format="string"),
     *              @OA\Property(property="data", type="object",
     *                  ref="#/components/schemas/UserResource"
     *              ),
     *          ),
     *      ),
     *      @OA\Response(
     *          response=401,
     *          description="Unauthenticated",
     *          @OA\JsonContent(ref="#/components/schemas/ErrorResource")
     *      ),
     *      @OA\Response(
     *          response=403,
     *          description="Forbidden",
     *          @OA\JsonContent(ref="#/components/schemas/ErrorResource")
     *      ),
     *      @OA\Response(
     *          response=400,
     *          description="Bad Request",
     *          @OA\JsonContent(ref="#/components/schemas/ErrorResource")
     *      ),
     *      @OA\Response(
     *          response=404,
     *          description="Not Found",
     *          @OA\JsonContent(ref="#/components/schemas/ErrorResource")
     *      ),
     *  )
     */
    public function userProfile()
    {
        try {
            // Check if user is authenticated
            if (!auth('api')->check()) {
                return $this->errorResponse('User not authenticated', Response::HTTP_UNAUTHORIZED);
            }

            $user = auth('api')->user();
            if (!$user || !isset($user->customer_id)) {
                return $this->errorResponse('Invalid user or customer ID not found', Response::HTTP_UNAUTHORIZED);
            }

            $customer_id = $user->customer_id;
            $customer = Customer::where('customer_id', $customer_id)->first();

            if (!$customer) {
                return $this->errorResponse('Customer not found', Response::HTTP_NOT_FOUND);
            }

            // Explicit flags for Social Hub / posting gates (FE historically lost these)
            $payload = $customer->toArray();
            $payload['email_verified'] = ! empty($customer->email_verified_at);
            $payload['phone_verified'] = ! empty($customer->phone_verified_at);
            // The account type comes from the server; the website must not decide it (Site Review 2).
            $payload['account_type'] = $customer->isBusinessAccount() ? 'business' : 'basic';
            // Internal fields the website never uses (Site Review 13).
            foreach (self::PROFILE_HIDDEN_FIELDS as $field) {
                unset($payload[$field]);
            }

            return $this->successResponse($payload, '', Response::HTTP_OK);
        } catch (\Tymon\JWTAuth\Exceptions\TokenExpiredException $e) {
            return $this->errorResponse('Token has expired', Response::HTTP_UNAUTHORIZED);
        } catch (\Tymon\JWTAuth\Exceptions\TokenInvalidException $e) {
            return $this->errorResponse('Token is invalid', Response::HTTP_UNAUTHORIZED);
        } catch (\Tymon\JWTAuth\Exceptions\JWTException $e) {
            return $this->errorResponse('Token error: ' . $e->getMessage(), Response::HTTP_UNAUTHORIZED);
        } catch (\Exception $e) {
            return $this->errorResponse('Error retrieving user profile: ' . $e->getMessage(), Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * Get the token array structure.
     *
     * @param  string $token
     *
     * @return \Illuminate\Http\JsonResponse
     */
    protected function createNewToken($token)
    {
        $response = [
            'access_token' => $token,
            'token_type' => 'bearer',
            'expires_in' => auth('api')->factory()->getTTL() * 60,
            'user' => auth('api')->user()
        ];

        return $this->successResponse($response, '', Response::HTTP_OK);
    }

    /**
     * Debug endpoint to test authentication status
     */
    public function debugAuth(Request $request)
    {
        $headers = $request->headers->all();
        $authHeader = $request->header('Authorization');
        
        return response()->json([
            'success' => true,
            'message' => 'Debug information',
            'headers' => $headers,
            'auth_header' => $authHeader,
            'has_token' => !empty($authHeader),
            'token_preview' => $authHeader ? substr($authHeader, 0, 50) . '...' : null,
            'jwt_config' => [
                'secret_set' => !empty(config('jwt.secret')),
                'algo' => config('jwt.algo'),
                'ttl' => config('jwt.ttl'),
                'refresh_ttl' => config('jwt.refresh_ttl'),
            ]
        ]);
    }

    /**
     * @OA\Post(
     * path="/v1/auth/register",
     *     tags={"Auth"},
     *     summary="Register a new user",
     *     @OA\RequestBody(
     *         @OA\MediaType(
     *             mediaType="application/json",
     *             @OA\Schema(
     *                 @OA\Property(
     *                     property="first_name",
     *                     type="string"
     *                 ),
     *                 @OA\Property(
     *                     property="last_name",
     *                     type="string"
     *                 ),
     *                 @OA\Property(
     *                     property="email",
     *                     type="string"
     *                 ),
     *                 @OA\Property(
     *                     property="password",
     *                     type="string"
     *                 ),
     *                 @OA\Property(
     *                     property="password_confirmation",
     *                     type="string"
     *                 ),
     *                 example={"first_name": "Will", "last_name": "Smith", "email": "will.smith@mail.com", "password": "Password.123", "password_confirmation": "Password.123"}
     *             )
     *         )
     *     ),
     *     @OA\Response(
     *         response=200,
     *         description="OK",
     *          @OA\JsonContent(
     *              @OA\Property(property="status", type="string", format="string"),
     *              @OA\Property(property="message", type="string", format="string"),
     *              @OA\Property(property="data", type="object",
     *                 @OA\Property(
     *                     property="id",
     *                     type="integer"
     *                 ),
     *                 @OA\Property(
     *                     property="first_name",
     *                     type="string"
     *                 ),
     *                 @OA\Property(
     *                     property="last_name",
     *                     type="string"
     *                 ),
     *                 @OA\Property(
     *                     property="email",
     *                     type="string"
     *                 ),
     *                 @OA\Property(
     *                     property="role",
     *                     type="string"
     *                 ),
     *              ),
     *          ),
     *     ),
     *     @OA\Response(
     *         response=400,
     *         description="Bad Request",
     *         @OA\JsonContent(ref="#/components/schemas/ErrorResource")
     *     ),
     *     @OA\Response(
     *         response=500,
     *         description="Internal Server Error",
     *         @OA\JsonContent(ref="#/components/schemas/ErrorResource")
     *     )
     * )
     */
    public function register()
    {
        $userType = request()->input('user_type', 'basic');
        $isBusiness = $userType === 'business';

        $rules = [
            'first_name' => 'required',
            'last_name' => 'required',
            'username' => 'nullable|string|max:100|unique:customer,username',
            'email' => 'required|email|unique:customer',
            'password' => ['required', 'same:password_confirmation', Password::min(8)->letters()->numbers()],
            'password_confirmation' => 'required',
            'referral_code' => 'nullable|string|max:20',
            'phone' => 'nullable|string|max:30',
            'user_type' => 'nullable|in:basic,business',
            'country' => 'nullable|string|max:100',
            'city' => 'nullable|string|max:100',
            // Onboarding free-post promo (WWA / CarServices business signup)
            'onboarding_promo_code' => 'nullable|string|max:64',
            'promo_code' => 'nullable|string|max:64',
            'signup_platform' => 'nullable|string|max:32',
            'platform' => 'nullable|string|max:32',
        ];

        if ($isBusiness) {
            // Short global signup: business name + email + phone only.
            // Company docs / VAT / tax / address completed after login.
            $rules['business_name'] = 'required|string|max:255';
            $rules['phone'] = 'nullable|string|max:30';
            // Clive: category chosen at signup (homepage category → dashboard)
            $rules['business_category'] = 'required|string|max:100';
            $rules['company_registration_number'] = 'nullable|string|max:50';
            $rules['vat_number'] = 'nullable|string|max:50';
            $rules['tax_number'] = 'nullable|string|max:50';
            $rules['city'] = 'nullable|string|max:100';
            $rules['country'] = 'nullable|string|max:100';
        }

        $validator = FacadesValidator::make(request()->all(), $rules);

        if ($validator->fails()) {
            return $this->errorResponse($validator->errors()->first(), Response::HTTP_BAD_REQUEST);
        }

        $onboardingCode = trim((string) (request()->onboarding_promo_code ?: request()->promo_code ?: ''));
        $signupPlatform = app(OnboardingPromoCreditService::class)->normalizePlatform(
            request()->signup_platform ?: request()->platform ?: 'wwa'
        );
        $pendingOnboardingGrant = null;
        $promoCreditsGrant = null;

        if ($isBusiness && $onboardingCode !== '') {
            $codeCheck = app(OnboardingPromoCreditService::class)->validateOnboardingCode(
                $onboardingCode,
                $signupPlatform
            );
            if (! ($codeCheck['valid'] ?? false)) {
                return $this->errorResponse(
                    $codeCheck['message'] ?? 'Invalid onboarding promo code',
                    Response::HTTP_BAD_REQUEST
                );
            }
            $pendingOnboardingGrant = $onboardingCode;
        }

        $verification = app(VerificationService::class);
        $email = strtolower(trim(request()->email));
        $phone = request()->phone;

        // Clive: smooth signup — do NOT block registration on OTP.
        // Email / KYC verification happens after signup (before / on first post).

        try {
            DB::beginTransaction();
            $ip = request()->ip();
            $currentUserInfo = Location::get($ip);
            $regionName = "";
            $cityName = "";
            $countryName = "";
            $zipCode = "";
            $latitude = "";
            $longitude = "";
            if ($currentUserInfo) {
                $regionName = $currentUserInfo->regionName;
                $cityName = $currentUserInfo->cityName;
                $countryName = $currentUserInfo->countryName;
                $zipCode = $currentUserInfo->zipCode;
                $latitude = $currentUserInfo->latitude;
                $longitude = $currentUserInfo->longitude;
            }

            $customer = new Customer();
            $customer->customer_uid = Str::random(10);
            $customer->first_name = request()->first_name;
            $customer->last_name = request()->last_name;
            if (request()->username && Schema::hasColumn('customer', 'username')) {
                $customer->username = request()->username;
            }
            $customer->affiliate_id = "";
            $customer->affiliated_members = 0;
            $customer->email = $email;
            $customer->password_hash = bcrypt(request()->password);
            $customer->ip_address = $ip;
            $customer->ip_location = $regionName . ', ' . $cityName . ', ' . $countryName . '-' . $zipCode;
            $customer->ip_latlng = $latitude . ',' . $longitude;

            if (Schema::hasColumn('customer', 'user_type')) {
                $customer->user_type = $isBusiness ? 'business' : 'basic';
            }
            if ($isBusiness && Schema::hasColumn('customer', 'business_kyc_deadline_at')) {
                // Business accounts must verify within 3 months of registering.
                $customer->business_kyc_deadline_at = now()->addMonths(3);
            }
            if ($phone && Schema::hasColumn('customer', 'phone')) {
                $customer->phone = $phone;
            }
            if (request()->country && Schema::hasColumn('customer', 'country')) {
                $customer->country = request()->country;
            }
            if (request()->city && Schema::hasColumn('customer', 'city')) {
                $customer->city = request()->city;
            }
            if ($isBusiness && Schema::hasColumn('customer', 'business_category')) {
                $customer->business_category = request()->business_category;
            }

            if ($verification->isEmailVerified($email)) {
                $customer->email_verified_at = now();
            }
            if ($phone && $verification->isPhoneVerified($phone) && Schema::hasColumn('customer', 'phone_verified_at')) {
                $customer->phone_verified_at = now();
            }

            $customer->save();

            if ($isBusiness) {
                $businessName = request()->business_name;
                $slug = Str::slug($businessName);
                $baseSlug = $slug;
                $counter = 1;
                while (CustomerBusiness::where('slug', $slug)->exists()) {
                    $slug = $baseSlug . '-' . $counter++;
                }

                $categoryId = null;
                $categorySlug = request()->business_category;
                if ($categorySlug) {
                    $category = Category::where('slug', $categorySlug)->first();
                    $categoryId = $category?->category_id;
                }

                // Only join the parts that were filled in, so an empty city and country don't save ",".
                $address = collect([request()->city, request()->country])
                    ->map(fn ($part) => trim((string) $part))
                    ->filter()
                    ->implode(', ');

                $createPayload = [
                    'customer_id' => $customer->customer_id,
                    'slug' => $slug,
                    'business_name' => $businessName,
                    'business_phone_number' => $phone ?? '',
                    'business_address' => $address, // '' when no city or country (column is NOT NULL)
                    'business_email' => $email,
                    'business_owner' => request()->first_name . ' ' . request()->last_name,
                    'business_company_registration' => request()->company_registration_number ?: null,
                    'business_company_no' => request()->company_registration_number ?: null,
                    'business_company_name' => $businessName,
                    'personal_email' => $email,
                    'personal_phone_number' => $phone,
                    'category_id' => $categoryId,
                    'vat_number' => request()->vat_number,
                    // customer_business.status is ENUM(inactive, active) — pending truncates and 500s signup
                    'status' => 'active',
                ];
                if (Schema::hasColumn('customer_business', 'duns_number')) {
                    $createPayload['duns_number'] = request()->duns_number;
                }
                if (Schema::hasColumn('customer_business', 'incorporation_date')) {
                    $createPayload['incorporation_date'] = request()->incorporation_date;
                }
                if (Schema::hasColumn('customer_business', 'postal_code')) {
                    $createPayload['postal_code'] = request()->postal_code;
                }
                if (Schema::hasColumn('customer_business', 'business_website')) {
                    $createPayload['business_website'] = request()->website ?: request()->business_website;
                }
                if (Schema::hasColumn('customer_business', 'business_category_slug')) {
                    $createPayload['business_category_slug'] = $categorySlug;
                }
                if (Schema::hasColumn('customer_business', 'business_category') && request()->business_category_name) {
                    $createPayload['business_category'] = request()->business_category_name;
                }
                CustomerBusiness::create($createPayload);
            }

            $userReferral = ReferralService::processRegistrationReferral($customer, request()->referral_code);

            if ($isBusiness && $pendingOnboardingGrant) {
                $business = CustomerBusiness::where('customer_id', $customer->customer_id)->first();
                $promoCreditsGrant = app(OnboardingPromoCreditService::class)->grantOnSignup(
                    (int) $customer->customer_id,
                    $pendingOnboardingGrant,
                    $signupPlatform,
                    $business ? (int) ($business->id ?? $business->customer_business_id ?? 0) ?: null : null
                );
                if (! ($promoCreditsGrant['ok'] ?? false)) {
                    throw new \RuntimeException($promoCreditsGrant['message'] ?? 'Failed to apply promo code');
                }
            }

            DB::commit();
        } catch (\Exception $e) {
            DB::rollBack();
            return $this->errorResponse($e->getMessage(), Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        $responseData = [
            'customer' => $customer,
            'user_type' => $isBusiness ? 'business' : 'basic',
        ];

        if ($isBusiness) {
            $responseData['business'] = CustomerBusiness::where('customer_id', $customer->customer_id)->first();
        }

        if (! empty($promoCreditsGrant['ok'])) {
            $responseData['promo_credits'] = $promoCreditsGrant['summary'] ?? [];
            $responseData['promo_credits_message'] = $promoCreditsGrant['message'] ?? null;
        }

        if ($userReferral) {
            $responseData['referral'] = [
                'welcome_discount' => $userReferral->getReferredDiscountInfo(),
                'referrer_name' => $userReferral->referrerUser->name ?? 'A friend',
            ];
        }

        return $this->successResponse($responseData, 'Register success', Response::HTTP_CREATED);
    }

    /**
     * @OA\Post(
     * path="/v1/auth/forgot-password",
     *   tags={"Auth"},
     *   summary="Forgot password user",
     *   @OA\RequestBody(
     *         @OA\MediaType(
     *             mediaType="application/json",
     *             @OA\Schema(
     *                 @OA\Property(
     *                     property="email",
     *                     type="string"
     *                 ),
     *                 example={"email": "string"}
     *             )
     *         )
     *     ),
     *   @OA\Response(
     *      response=200,
     *      description="OK",
     *          @OA\JsonContent(
     *              @OA\Property(property="status", type="string", format="string"),
     *              @OA\Property(property="message", type="string", format="string"),
     *              @OA\Property(property="data", type="object",
     *                  ref="#/components/schemas/UserResource"
     *              ),
     *          ),
     *   ),
     *   @OA\Response(
     *      response=401,
     *      description="Unauthenticated",
     *      @OA\JsonContent(ref="#/components/schemas/ErrorResource")
     *   ),
     *   @OA\Response(
     *      response=400,
     *      description="Bad Request",
     *      @OA\JsonContent(ref="#/components/schemas/ErrorResource")
     *   ),
     *   @OA\Response(
     *      response=403,
     *      description="Forbidden",
     *      @OA\JsonContent(ref="#/components/schemas/ErrorResource")
     *   )
     *)
     **/
    public function forgotPassword(Request $request)
    {
        $input = $request->only('email');
        $validator = FacadesValidator::make($input, [
            'email' => 'required|email',
        ]);

        if ($validator->fails()) {
            return $this->errorResponse($validator->errors()->first(), RESPONSE::HTTP_UNPROCESSABLE_ENTITY);
        }

        $email = strtolower(trim($input['email']));
        $user = Customer::where('email', $email)->first();

        // Always return success to avoid email enumeration.
        if ($user) {
            $plainToken = Str::random(64);
            // One row per email. upsert (INSERT ... ON DUPLICATE KEY UPDATE) is a single statement,
            // so two quick "forgot password" requests no longer clash on the email key (500).
            DB::table('password_resets')->upsert(
                [['email' => $email, 'token' => Hash::make($plainToken), 'created_at' => now()]],
                ['email'],
                ['token', 'created_at']
            );

            $frontend = rtrim(config('verification.frontend_url', env('FRONTEND_URL', env('APP_FRONTEND_URL', 'http://localhost:3000'))), '/');
            $resetUrl = $frontend.'/reset-password?token='.urlencode($plainToken).'&email='.urlencode($email);

            MailHelper::sendForgotPasswordEmail($user, $resetUrl);
        } else {
            Log::info('Forgot password requested for unknown email');
        }

        return $this->successResponse(null, 'If that email exists, a reset link has been sent.', Response::HTTP_OK);
    }

    public function resetPassword(Request $request)
    {
        $input = $request->only('email', 'token', 'password', 'password_confirmation');
        $validator = FacadesValidator::make($input, [
            'email' => 'required|email',
            'token' => 'required|string',
            'password' => 'required|confirmed|min:8',
        ]);

        if ($validator->fails()) {
            return $this->errorResponse($validator->errors()->first(), Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $email = strtolower(trim($input['email']));
        $row = DB::table('password_resets')->where('email', $email)->first();
        if (! $row || ! Hash::check($input['token'], $row->token)) {
            return $this->errorResponse('Invalid or expired reset token.', Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        if (Carbon::parse($row->created_at)->addMinutes(60)->isPast()) {
            DB::table('password_resets')->where('email', $email)->delete();

            return $this->errorResponse('Reset token has expired. Request a new link.', Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $user = Customer::where('email', $email)->first();
        if (! $user) {
            return $this->errorResponse('Account not found.', Response::HTTP_NOT_FOUND);
        }

        $user->password_hash = bcrypt($request->password);
        $user->updated_at = Carbon::now();
        $user->save();

        DB::table('password_resets')->where('email', $email)->delete();

        return $this->successResponse(null, 'Password updated successfully. You can sign in now.', Response::HTTP_OK);
    }

    /**
     * Authenticated password change (requires current password).
     */
    public function changePassword(Request $request)
    {
        $validator = FacadesValidator::make($request->all(), [
            'current_password' => 'required|string',
            'password' => 'required|confirmed|min:8',
        ]);

        if ($validator->fails()) {
            return $this->errorResponse($validator->errors()->first(), Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        /** @var Customer|null $user */
        $user = auth()->user();
        if (! $user) {
            return $this->errorResponse('Unauthenticated.', Response::HTTP_UNAUTHORIZED);
        }

        if (! Hash::check($request->current_password, $user->password_hash)) {
            return $this->errorResponse('Current password is incorrect.', Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $user->password_hash = bcrypt($request->password);
        $user->save();

        return $this->successResponse(null, 'Password changed successfully.', Response::HTTP_OK);
    }
}
