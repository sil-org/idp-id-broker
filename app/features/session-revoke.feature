Feature: Revoking IdP sessions when a user is locked or deactivated

  Background:
    Given the user store is empty
      And the IdP API is configured
      And the database contains a user

  Scenario Outline: Revoke sessions only when a user is blocked from logging in
    When I change the user's <property> property to <value>
    Then exactly <requests> session revocation requests should have been sent
      And each request should be a POST to the session revocation endpoint
      And each request should carry the IdP API key as a bearer token
      And each request body should contain only that user's employee_id

    Examples:
      | property   | value  | requests |
      | locked     | yes    | 1        |
      | active     | no     | 1        |
      | first_name | Robert | 0        |

  Scenario: Send one request when a user is locked and deactivated at once
    When I lock and deactivate that user in one save
    Then exactly 1 session revocation request should have been sent

  Scenario Outline: Do not revoke sessions for other changes
    Given that user has a locked property value of <initialLocked>
      And that user has a active property value of <initialActive>
      And no session revocation requests have been sent
    When I change the user's <property> property to <value>
    Then exactly 0 session revocation requests should have been sent

    Examples:
      | initialLocked | initialActive | property     | value |
      | no            | yes           | display_name | Bob   |
      | yes           | yes           | locked       | no    |
      | no            | no            | active       | yes   |
      | yes           | yes           | display_name | Bob   |
      | no            | no            | display_name | Bob   |

  Scenario: Do not revoke sessions when creating a locked, inactive user
    Given no session revocation requests have been sent
    When I create a new locked, inactive user
    Then exactly 0 session revocation requests should have been sent

  Scenario: Do not call the IdP when it is not configured
    Given the IdP API is not configured
    When I change the user's locked property to yes
    Then exactly 0 session revocation requests should have been sent
      And I see the user's locked property is yes

  Scenario: Log an error when only part of the IdP API configuration is set
    Given the IdP API host is set but its key is not
    When I change the user's locked property to yes
    Then exactly 0 session revocation requests should have been sent
      And an error about revoking IdP sessions should have been logged
      And I see the user's locked property is yes

  Scenario: Still save the change when the IdP returns an error
    Given the IdP API will respond with status 500
    When I change the user's locked property to yes
    Then exactly 1 session revocation request should have been sent
      And an error about revoking IdP sessions should have been logged
      And I see the user's locked property is yes

  Scenario: Still save the change when the IdP cannot be reached
    Given the IdP API cannot be reached
    When I change the user's active property to no
    Then exactly 1 session revocation request should have been sent
      And an error about revoking IdP sessions should have been logged
      And I see the user's active property is no
