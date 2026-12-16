<?php

namespace Sil\SilIdBroker\Behat\Context\fakes;

use yii\log\Target;

/**
 * A *FAKE* Log Target (for Yii2) that lets tests examine what was logged.
 */
class FakeLogTarget extends Target
{
    /**
     * Keep every message. The parent clears them on a final flush, which Yii also does when another target
     * fails, so the first flush of a test run could lose the messages the test needs to examine.
     */
    public function collect($messages, $final)
    {
        $this->messages = array_merge(
            $this->messages,
            static::filterMessages($messages, $this->getLevels(), $this->categories, $this->except)
        );
    }

    public function export()
    {
        // No op
    }

    public function getLoggedMessagesJson()
    {
        return \json_encode($this->messages, JSON_PRETTY_PRINT);
    }
}
