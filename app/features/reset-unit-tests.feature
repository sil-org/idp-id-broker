Feature: Password Reset
  Users can initiate a password reset, which stores a reset record in the database and sends an email with a
  unique URL for completing a password reset sequence.

  Scenario: Create a password reset for a user
    Given there is a user in the database
    And that user has a "manager_email" property value of "manager@example.com"
    When the user requests a password reset
    Then a reset record exists for the user
    And the reset record has a non-empty UUID
    And the reset creation should have been logged without the UUID
    And the reset record has an expiry in the future

  Scenario: Create a password reset for a user with no password recovery options
    Given there is a user in the database
    And the user has no password recovery methods
    And that user has a "manager_email" property value of "manager@example.com"
    When the user requests a password reset
    Then a "reset-self" email should be sent to their primary email
    And a "reset-on-behalf" email should be sent to "manager@example.com"
    And no other emails should be sent

  Scenario: Create a password reset for a user with no recovery options and no manager
    Given there is a user in the database
    And the user has no password recovery methods
    And the user has no manager email
    When the user requests a password reset
    Then a "reset-self" email should be sent to their primary email
    And no other emails should be sent

  Scenario: Create a password reset for a user with a password recovery email
    Given there is a user in the database
    And the user has a password recovery email "recovery@example.com"
    When the user requests a password reset
    Then a "reset-self" email should be sent to their primary email
    And a "reset-self" email should be sent to "recovery@example.com"
    And no other emails should be sent

  Scenario Outline: Create a password reset for a user whose primary email matches a recovery email in any case
    Given there is a user in the database whose primary email "<primaryEmail>" is also a lowercase password recovery email
    When the user requests a password reset
    Then a "reset-self" email should be sent to "<primaryEmail>"
    And no other emails should be sent

    Examples:
      | primaryEmail              |
      | personal_only@example.org |
      | Personal_Only@Example.org |

  Scenario: Create a password reset for a user whose primary email is also a password recovery email
    Given there is a user in the database
    And the user's primary email is also a password recovery email
    When the user requests a password reset
    Then a "reset-self" email should be sent to their primary email
    And no other emails should be sent

  Scenario: Add the user's name to the to address of a password reset sent to their password recovery email
    Given there is a user in the database
    And the user has a password recovery email "recovery@example.com"
    When the user requests a password reset
    Then the "reset-self" email sent to "recovery@example.com" should be addressed to their name

  Scenario: Do not add the user's name to the to address of a password reset sent to their manager
    Given there is a user in the database
    And the user has no password recovery methods
    And that user has a "manager_email" property value of "manager@example.com"
    When the user requests a password reset
    Then the "reset-on-behalf" email sent to "manager@example.com" should NOT be addressed to their name

  Scenario: Create a password reset for a user who has one already
    Given there is a user in the database with a valid password reset
    When the user requests a password reset
    Then a reset record exists for the user
    And the reset record has an expiry in the future
    And a "reset-self" email should be sent to their primary email

  Scenario: Create a password reset for a user who has an expired reset
    Given there is a user in the database with an expired password reset
    When the user requests a password reset
    Then a reset record exists for the user
    And the reset record has an expiry in the future
    And a "reset-self" email should be sent to their primary email

  Scenario: Create a password reset with the "include manager" option
    Given there is a user in the database with a valid password reset
    And that user has a "manager_email" property value of "manager@example.com"
    And the user has no password recovery methods
    When the user requests a password reset with "include manager" enabled
    Then a "reset-self" email should be sent to their primary email
    And a "reset-on-behalf" email should be sent to "manager@example.com"
    And no other emails should be sent

  Scenario Outline: Do not create a password reset for a user with active=<active> and locked=<locked>
    Given there is a user in the database
    And the user has no password recovery methods
    And that user has a "manager_email" property value of "manager@example.com"
    And that user has a "active" property value of "<active>"
    And that user has a "locked" property value of "<locked>"
    When the user requests a password reset with "include manager" enabled
    Then no reset record exists for the user
    And no other emails should be sent

    Examples:
      | active | locked |
      | no     | no     |
      | yes    | yes    |
      | no     | yes    |

  Scenario: Verify a password reset
    Given there is a user in the database
    And the user has requested a password reset
    When the user submits the reset for verification
    Then the reset will become expired

  Scenario Outline: Keep the reset UUID out of logged URLs
    When the log prefix is generated for a request to "<url>"
    Then the logged URL should be "<loggedUrl>"

    Examples:
      | url                                                | loggedUrl                                    |
      | /reset/0b1c2d3e-4f50-4617-8293-a4b5c6d7e8f9/verify | /reset/[redacted]/verify                     |
      | /reset/0b1c2d3e-4f50-4617-8293-a4b5c6d7e8f9?a=b    | /reset/[redacted]?a=b                        |
      | /reset                                             | /reset                                       |
      | /user/12345/mfa?rpOrigin=https://example.org       | /user/12345/mfa?rpOrigin=https://example.org |
