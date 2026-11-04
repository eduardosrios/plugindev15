<?php
/* TorqueHarbor modification 2026-10-28: namespace isolated with PHP-Scoper 0.18.20. Original license and copyright notices are retained. Dynamic lookup corrections are documented in THIRD-PARTY-NOTICES.md. */


declare (strict_types=1);
namespace TorqueHarborVendor\Sabberworm\CSS\Comment;

/**
 * A standard implementation of this interface is available in the `CommentContainer` trait.
 */
interface Commentable
{
    /**
     * @param list<Comment> $comments
     */
    public function addComments(array $comments): void;
    /**
     * @return list<Comment>
     */
    public function getComments(): array;
    /**
     * @param list<Comment> $comments
     */
    public function setComments(array $comments): void;
}
