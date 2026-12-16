<?php

namespace Sil\SilIdBroker\Behat\Context\fakes;

use yii\log\Target;

/**
 * A *FAKE* Log Target (for Yii2) that lets tests examine what was logged.
 */
class FakeLogTarget extends Target
{
    /**
     * Keep every message for the test to examine. The parent clears them when it exports, which happens at
     * `exportInterval` and whenever `$final` is true. Yii's Dispatcher passes `$final = true` when it reports
     * that another target failed. Unlike the parent, this never adds a context message.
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
