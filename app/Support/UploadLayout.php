<?php

namespace App\Support;

/**
 * Where the upload panel sits on the main page.
 *
 * The admin picks a default for everyone (the upload_layout setting) and each
 * user can pick their own in their profile (users.upload_layout). A null user
 * value means "use the admin's default". The same goes for showing My Shares
 * in the empty space beside the panel.
 */
final class UploadLayout
{
    public const SETTING_LAYOUT = 'upload_layout';

    public const SETTING_SHOW_MY_SHARES = 'upload_show_my_shares';

    /** The panel floats in the middle of the page. */
    public const CENTER = 'center';

    /** The panel floats on the left, as Erugo has always done. */
    public const LEFT = 'left';

    /** The panel floats on the right. */
    public const RIGHT = 'right';

    /** The panel runs the full height of the left edge. */
    public const DOCKED_LEFT = 'docked_left';

    /** The panel runs the full height of the right edge. */
    public const DOCKED_RIGHT = 'docked_right';

    public const LAYOUTS = [
        self::CENTER,
        self::LEFT,
        self::RIGHT,
        self::DOCKED_LEFT,
        self::DOCKED_RIGHT,
    ];

    public const DEFAULT = self::LEFT;
}
