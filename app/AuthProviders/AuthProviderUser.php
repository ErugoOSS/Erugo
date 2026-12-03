<?php

namespace App\AuthProviders;

class AuthProviderUser
{


  public $sub;
  public $name;
  public $email;
  public $avatar;
  public $verified;

  public function __construct($user)
  {

    //we need all the data to be set
    if (!isset($user['sub']) || !isset($user['name']) || !isset($user['email']) || !isset($user['verified'])) {
      throw new \Exception('Missing required data');
    }

    $this->sub = $user['sub'];
    $this->name = $user['name'];
    $this->email = $user['email'];
    $this->avatar = $user['avatar'];
    $this->verified = $user['verified'];
  }

  /**
   * Whether the provider says it has checked that the user owns this email.
   * Providers send this as a bool or as the text "true"; anything else,
   * missing included, counts as not verified.
   */
  public function hasVerifiedEmail(): bool
  {
    return filter_var($this->verified, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) === true;
  }
}
