<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\AuthProvider;
use Illuminate\Support\MessageBag;
use Illuminate\Support\Facades\Validator;
use App\Services\SettingsService;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Controller responsible for managing authentication providers
 * 
 * This controller handles CRUD operations for authentication providers
 * such as OAuth, SAML, OpenID Connect, etc. It includes both admin-only endpoints
 * and public-facing endpoints.
 */
class AuthProvidersController extends Controller
{
  /**
   * Build the callback URL for an auth provider using the application_url setting
   * 
   * @param string $uuid UUID of the auth provider
   * @return string The callback URL
   */
  private function buildCallbackUrl($uuid)
  {
    $settingsService = app(SettingsService::class);
    $applicationUrl = $settingsService->get('application_url');
    
    // Remove trailing slash if present
    $applicationUrl = rtrim($applicationUrl, '/');
    
    return $applicationUrl . '/auth/provider/' . $uuid . '/callback';
  }

  /**
   * Retrieve all authentication providers with complete information
   * 
   * This admin-only endpoint returns all details about each auth provider,
   * including configuration and metadata from the provider class.
   * 
   * @return \Illuminate\Http\JsonResponse JSON response with all auth providers
   */
  public function index()
  {
    // Fetch all auth providers from the database
    $authProviders = AuthProvider::all();

    // Transform each provider to include details from its provider class
    $authProviders = $authProviders->map(function ($authProvider) {
      // Get the fully qualified provider class name
      $class = $this->getProviderClass($authProvider->provider_class);
      //does the class exist?
      if (!$this->classExists($class)) {
        return null;
      }

      return $this->present($authProvider, $class);
    });

    //remove nulls
    $authProviders = $authProviders->filter(function ($authProvider) {
      return $authProvider !== null;
    });

    //convert back to array
    $authProvidersArray = [];
    foreach ($authProviders as $authProvider) {
      $authProvidersArray[] = $authProvider;
    }


    // Return JSON response with success status and data
    return response()->json(
      [
        'status' => 'success',
        'message' => 'Auth providers fetched successfully',
        'data' => [
          'authProviders' => $authProvidersArray
        ]
      ]
    );
  }

  /**
   * Get the callback URL for a specific authentication provider by UUID
   * 
   * This endpoint returns the callback URL for a given auth provider UUID.
   * 
   * @param string $uuid UUID of the auth provider
   * @return \Illuminate\Http\JsonResponse JSON response with the callback URL
   */
  public function getCallbackUrl($uuid)
  {
    return response()->json([
      'status' => 'success',
      'message' => 'Callback URL fetched successfully',
      'data' => [
        'callbackUrl' => $this->buildCallbackUrl($uuid)
      ]
    ]);
  }

  /**
   * Convert short class name to fully qualified class name
   * 
   * @param string $class Short class name
   * @return string Fully qualified class name
   */
  private function getProviderClass($class)
  {
    return "App\\AuthProviders\\" . $class . "AuthProvider";
  }

  /**
   * Add one authentication provider.
   *
   * The admin UI makes up the uuid before saving, so it can show the callback
   * URL while the form is still being filled in. Without one, it is made here.
   *
   * @param Request $request
   * @return \Illuminate\Http\JsonResponse
   */
  public function create(Request $request)
  {
    $input = $request->only(['name', 'class', 'enabled', 'allow_registration', 'uuid', 'provider_config']);

    // Stored in lower case, so compared in lower case too.
    if (isset($input['uuid']) && is_string($input['uuid'])) {
      $input['uuid'] = strtolower($input['uuid']);
    }

    $validator = Validator::make($input, [
      'name' => ['required', 'string', 'max:255'],
      'class' => ['required', 'string', Rule::in($this->providerTypes())],
      'enabled' => ['sometimes', 'boolean'],
      'allow_registration' => ['sometimes', 'boolean'],
      'uuid' => ['sometimes', 'nullable', 'uuid', 'unique:auth_providers,uuid'],
      'provider_config' => ['sometimes', 'array'],
      'provider_config.*' => ['nullable', 'string'],
    ]);

    $errors = $validator->errors()->toArray();

    // The config can only be checked once we know which kind of provider it is for.
    $class = null;
    if (!$validator->errors()->has('class')) {
      $class = $this->getProviderClass($input['class']);
      $config = $this->knownConfig($class, $input['provider_config'] ?? []);
      $errors += $this->configErrors($class, $config);
    }

    if ($errors) {
      return $this->validationError($errors);
    }

    $authProvider = new AuthProvider();
    $authProvider->name = $input['name'];
    $authProvider->provider_class = $input['class'];
    $authProvider->provider_config = $config;
    $authProvider->enabled = (bool) ($input['enabled'] ?? false);
    $authProvider->allow_registration = (bool) ($input['allow_registration'] ?? false);
    $authProvider->uuid = !empty($input['uuid']) ? strtolower($input['uuid']) : (string) Str::uuid();
    $authProvider->save();

    return response()->json([
      'status' => 'success',
      'message' => 'Auth provider created successfully',
      'data' => [
        'authProvider' => $this->present($authProvider, $class)
      ]
    ], 201);
  }

  /**
   * Change one authentication provider.
   *
   * The kind of provider and the uuid stay as they are. The uuid is part of
   * the callback URL the identity provider has been given. A secret left
   * empty keeps its stored value, as in bulkUpdate.
   *
   * @param Request $request
   * @param int $id ID of the authentication provider
   * @return \Illuminate\Http\JsonResponse
   */
  public function update(Request $request, $id)
  {
    $authProvider = AuthProvider::find($id);
    $class = $authProvider ? $this->getProviderClass($authProvider->provider_class) : null;

    if (!$authProvider || !$this->classExists($class)) {
      return response()->json(
        [
          'status' => 'error',
          'message' => 'Auth provider not found'
        ],
        404
      );
    }

    $input = $request->only(['name', 'enabled', 'allow_registration', 'provider_config']);

    $validator = Validator::make($input, [
      'name' => ['required', 'string', 'max:255'],
      'enabled' => ['sometimes', 'boolean'],
      'allow_registration' => ['sometimes', 'boolean'],
      'provider_config' => ['sometimes', 'array'],
      'provider_config.*' => ['nullable', 'string'],
    ]);

    $errors = $validator->errors()->toArray();

    $config = $authProvider->provider_config;
    if (!$validator->errors()->has('provider_config') && !$validator->errors()->has('provider_config.*')
      && !$this->hasConfigErrors($errors) && array_key_exists('provider_config', $input)) {
      $withSecrets = $this->keepStoredSecrets([
        'id' => $authProvider->id,
        'provider_config' => $this->knownConfig($class, $input['provider_config']),
      ]);
      $config = $withSecrets['provider_config'];
      $errors += $this->configErrors($class, $config);

      // A saved secret that wasn't kept (see keepStoredSecrets) would only be
      // reported as "required", which doesn't say why it is being asked for.
      $stored = (array) $authProvider->provider_config;
      foreach ($class::getSecretConfigKeys() as $key) {
        if (isset($errors['provider_config.' . $key]) && ($stored[$key] ?? '') !== '' && ($config[$key] ?? '') === '') {
          $errors['provider_config.' . $key] = ['Enter this again to save a change to the base URL or tenant ID.'];
        }
      }
    }

    if ($errors) {
      return $this->validationError($errors);
    }

    $authProvider->name = $input['name'];
    $authProvider->provider_config = $config;
    if (array_key_exists('enabled', $input)) {
      $authProvider->enabled = (bool) $input['enabled'];
    }
    if (array_key_exists('allow_registration', $input)) {
      $authProvider->allow_registration = (bool) $input['allow_registration'];
    }
    $authProvider->save();

    return response()->json([
      'status' => 'success',
      'message' => 'Auth provider updated successfully',
      'data' => [
        'authProvider' => $this->present($authProvider, $class)
      ]
    ]);
  }

  /**
   * One provider as the admin UI gets it. Secrets are left out.
   */
  private function present(AuthProvider $authProvider, string $class): array
  {
    return [
      'id' => $authProvider->id,
      'name' => $authProvider->name,
      'provider_name' => $class::getName(),
      'provider_description' => $class::getDescription(),
      'enabled' => (bool) $authProvider->enabled,
      'allow_registration' => (bool) $authProvider->allow_registration,
      'class' => $authProvider->provider_class,
      'provider_config' => $this->withoutSecrets($class, $authProvider->provider_config),
      'secrets_set' => $this->secretsSet($class, $authProvider->provider_config),
      'icon' => $class::getIcon(),
      'information_url' => $class::getInformationUrl(),
      'uuid' => $authProvider->uuid,
      'callback_url' => $this->buildCallbackUrl($authProvider->uuid)
    ];
  }

  /**
   * The submitted config, cut down to the fields this kind of provider has.
   */
  private function knownConfig(string $class, array $config): array
  {
    return array_intersect_key($config, $class::getEmptyProviderConfig());
  }

  /**
   * What the provider's own validator says about a config, keyed the way the
   * form names its fields: provider_config.client_id and so on.
   *
   * @return array<string, list<string>>
   */
  private function configErrors(string $class, array $config): array
  {
    $errors = [];
    foreach ($class::getValidator($config)->errors()->toArray() as $field => $messages) {
      $errors['provider_config.' . $field] = $messages;
    }

    return $errors;
  }

  private function hasConfigErrors(array $errors): bool
  {
    foreach (array_keys($errors) as $field) {
      if (str_starts_with($field, 'provider_config.')) {
        return true;
      }
    }

    return false;
  }

  private function validationError(array $errors)
  {
    return response()->json([
      'status' => 'error',
      'message' => 'Validation failed',
      'data' => ['errors' => $errors],
    ], 422);
  }

  /**
   * The kinds of provider there are, by short class name ("OIDC", "Google").
   *
   * @return list<string>
   */
  private function providerTypes(): array
  {
    $providerTypes = [];

    foreach (scandir(app_path('AuthProviders')) as $file) {
      if (preg_match('/^(\w+)AuthProvider\.php$/', $file, $matches)) {
        if (!in_array($matches[1], ['Base']) && $this->classExists($this->getProviderClass($matches[1]))) {
          $providerTypes[] = $matches[1];
        }
      }
    }

    return $providerTypes;
  }

  /**
   * Update multiple authentication providers in a single request
   * 
   * This admin-only endpoint allows bulk updating of provider configurations.
   * It validates each provider before saving any changes.
   * 
   * @param Request $request HTTP request containing provider data
   * @return \Illuminate\Http\JsonResponse Status of the update operation
   */
  public function bulkUpdate(Request $request)
  {
    // Get providers array from request
    $providers = $request->providers;
    // Create an empty message bag for validation errors
    $errorBag = new MessageBag();
    // Array to store valid providers
    $okToSave = [];

    // The UI never has the stored secrets, so fill them back in wherever the
    // admin left the field empty. This happens before validation because the
    // provider validators require client_secret.
    foreach ($providers as $index => $provider) {
      $providers[$index] = $this->keepStoredSecrets($provider);
    }

    // Validate each provider
    foreach ($providers as $provider) {
      if ($this->validateProvider($provider, $errorBag)) {
        $okToSave[] = $provider;
      }
    }

    // If there are validation errors, return error response
    if ($errorBag->isNotEmpty()) {
      return response()->json([
        'status' => 'error',
        'message' => 'Invalid provider config',
        'data' => [
          'errors' => $errorBag
        ]
      ], 422);
    }

    // Try to save all valid providers
    try {
      foreach ($okToSave as $provider) {
        $this->saveProvider($provider);
      }
    } catch (\Exception $e) {
      // If any save operation fails, log the details and return a generic error
      \Log::error('Error saving auth provider: ' . $e->getMessage());
      return response()->json([
        'status' => 'error',
        'message' => 'Error saving provider',
      ], 500);
    }

    // Return success response if all providers were saved
    return response()->json([
      'status' => 'success',
      'message' => 'Providers saved successfully'
    ]);
  }

  /**
   * Save a single provider to the database
   * 
   * @param array $provider Provider data to save
   * @return AuthProvider Updated auth provider model
   * @throws \Exception If provider not found
   */
  private function saveProvider($provider)
  {
    // Try to find existing provider by ID
    $authProvider = isset($provider['id'])
      ? AuthProvider::find($provider['id'])
      : null;

    // Create new provider if it doesn't exist
    if (!$authProvider) {
      $authProvider = new AuthProvider();
      $authProvider->name = $provider['name'];
      $authProvider->provider_class = $provider['class'];
      $authProvider->provider_config = $provider['provider_config'];
      $authProvider->enabled = $provider['enabled'];
      $authProvider->allow_registration = $provider['allow_registration'] ?? false;
      $authProvider->uuid = $provider['uuid'];
      $authProvider->save();

      return $authProvider;
    }

    // Update existing provider
    $authProvider->update([
      'name' => $provider['name'],
      'provider_config' => $provider['provider_config'],
      'enabled' => $provider['enabled'],
      'allow_registration' => $provider['allow_registration'] ?? false
    ]);

    return $authProvider;
  }

  /**
   * Validate a provider's configuration and add errors to error bag if invalid
   * 
   * This method validates both the base details (name, etc.) and the
   * provider-specific configuration.
   * 
   * @param array $provider Provider data to validate
   * @param MessageBag $errorBag Error bag to add validation errors to
   * @return bool True if provider is valid, false otherwise
   */
  private function validateProvider(array $provider, MessageBag $errorBag): bool
  {
    // Get the provider class to use its validator
    $class = $this->getProviderClass($provider['class']);
    //does the class exist?
    if (!$this->classExists($class)) {
      $errorBag->add($provider['id'], 'Provider class does not exist');
      return false;
    }
    // Validate provider-specific configuration
    $providerConfigValidator = $class::getValidator($provider['provider_config']);

    // Validate base details
    $baseDetailsValidator = Validator::make($provider, [
      'name' => ['required', 'string', 'max:255'],
      'uuid' => ['required', 'uuid']
    ]);

    $isValid = true;

    if (!isset($provider['id'])) {
      $provider['id'] = 'new-provider';
    }

    // Check if provider config is valid
    if ($providerConfigValidator->fails()) {
      $errorBag->add($provider['id'], $providerConfigValidator->errors());
      $isValid = false;
    }

    // Check if base details are valid
    if ($baseDetailsValidator->fails()) {
      $errorBag->add($provider['id'], $baseDetailsValidator->errors());
      $isValid = false;
    }

    return $isValid;
  }


  /**
   * Delete an authentication provider by its ID
   * 
   * This admin-only endpoint deletes the specified authentication provider
   * from the database.
   * 
   * @param int $id ID of the authentication provider to delete
   * @return \Illuminate\Http\JsonResponse JSON response with the result of the deletion
   */
  public function delete($id)
  {
    // Find the auth provider by ID
    $authProvider = AuthProvider::find($id);

    // Check if the auth provider exists
    if (!$authProvider) {
      return response()->json(
        [
          'status' => 'error',
          'message' => 'Auth provider not found'
        ],
        404
      );
    }

    // Delete the auth provider
    $authProvider->delete();

    // Return JSON response with success status
    return response()->json(
      [
        'status' => 'success',
        'message' => 'Auth provider deleted successfully'
      ]
    );
  }

  /**
   * Retrieve a list of available provider types
   * 
   * This method scans the AuthProviders namespace for classes that follow the
   * naming convention of XXXAuthProvider and returns their names.
   * 
   * @return \Illuminate\Http\JsonResponse JSON response with available provider types
   */
  public function listAvailableProviderTypes()
  {
    $providers = [];
    foreach ($this->providerTypes() as $providerType) {
      $class = $this->getProviderClass($providerType);
      $providers[] = [
        'name' => $class::getName(),
        'description' => $class::getDescription(),
        'icon' => $class::getIcon(),
        'class' => $providerType,
        'provider_config' => $class::getEmptyProviderConfig(),
        'secret_keys' => $class::getSecretConfigKeys(),
        'information_url' => $class::getInformationUrl()
      ];
    }
    return response()->json(
      [
        'status' => 'success',
        'message' => 'Available provider types fetched successfully',
        'data' => [
          'providers' => $providers
        ]
      ]
    );
  }



  /**
   * Retrieve a list of auth providers with minimal information
   * 
   * This public endpoint returns only the essential information about
   * enabled auth providers (ID, name, and icon) for use in login pages.
   * 
   * @return \Illuminate\Http\JsonResponse JSON response with simplified auth providers list
   */
  public function list()
  {
    // Fetch all auth providers from the database
    $authProviders = AuthProvider::where('enabled', true)->get();

    // Transform each provider to include only necessary public information
    $authProviders = $authProviders->map(function ($authProvider) {
      $class = $this->getProviderClass($authProvider->provider_class);
      //does the class exist?
      if (!$this->classExists($class)) {
        return null;
      }
      $icon = $class::getIcon();
      return [
        'id' => $authProvider->id,
        'name' => $authProvider->name,
        'icon' => $icon
      ];
    });

    //remove nulls
    $authProviders = $authProviders->filter(function ($authProvider) {
      return $authProvider !== null;
    });

    //convert back to array
    $authProvidersArray = [];
    foreach ($authProviders as $authProvider) {
      $authProvidersArray[] = $authProvider;
    }
    // Return JSON response with success status and data
    return response()->json(
      [
        'status' => 'success',
        'message' => 'Auth providers fetched successfully',
        'data' => [
          'authProviders' => $authProvidersArray
        ]
      ]
    );
  }

  /**
   * provider_config with every secret value blanked out.
   */
  private function withoutSecrets(string $class, $config): object
  {
    $config = (array) $config;

    foreach ($class::getSecretConfigKeys() as $key) {
      if (array_key_exists($key, $config)) {
        $config[$key] = '';
      }
    }

    return (object) $config;
  }

  /**
   * Which secret config keys have a value stored, e.g. ['client_secret' => true].
   */
  private function secretsSet(string $class, $config): object
  {
    $config = (array) $config;
    $set = [];

    foreach ($class::getSecretConfigKeys() as $key) {
      $set[$key] = isset($config[$key]) && (string) $config[$key] !== '';
    }

    return (object) $set;
  }

  /**
   * For an existing provider, put the stored value back for any secret the
   * request left empty. A secret only changes when a new value is sent.
   */
  private function keepStoredSecrets(array $provider): array
  {
    if (!isset($provider['id'])) {
      return $provider;
    }

    $existing = AuthProvider::find($provider['id']);
    if (!$existing) {
      return $provider;
    }

    // Use the stored class, not the submitted one, to decide what is secret.
    $class = $this->getProviderClass($existing->provider_class);
    if (!$this->classExists($class)) {
      return $provider;
    }

    $stored = (array) $existing->provider_config;
    $submitted = (array) ($provider['provider_config'] ?? []);

    // If the address the secret gets sent to changes (base_url, tenant),
    // the secret has to be typed in again. Otherwise an admin who can't see
    // the secret could point the provider at their own server and have
    // Erugo send it there on the next sign-in. The validator then asks for it.
    foreach (['base_url', 'tenant'] as $addressKey) {
      if (array_key_exists($addressKey, $submitted)
        && (string) $submitted[$addressKey] !== (string) ($stored[$addressKey] ?? '')) {
        $provider['provider_config'] = $submitted;
        return $provider;
      }
    }

    foreach ($class::getSecretConfigKeys() as $key) {
      if (($submitted[$key] ?? '') === '' && isset($stored[$key])) {
        $submitted[$key] = $stored[$key];
      }
    }

    $provider['provider_config'] = $submitted;

    return $provider;
  }

  private function classExists($class)
  {
    //can we find the file?
    $classWithoutNamespace = str_replace('App\\AuthProviders\\', '', $class);
    $path = app_path('AuthProviders/' . $classWithoutNamespace . '.php');
    if (!file_exists($path)) {
      return false;
    }
    //does the class exist?
    if (!class_exists($class)) {
      return false;
    }
    return true;
  }
}
