<?php

/**
 * Pony.fm - A community for pony fan music.
 * Copyright (C) 2015 Feld0.
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU Affero General Public License for more details.
 *
 * You should have received a copy of the GNU Affero General Public License
 * along with this program.  If not, see <http://www.gnu.org/licenses/>.
 */

namespace App\Commands;

use App\Facades\Notification;
use App\Library\ResourceFinder;
use App\Models\Comment;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;

class CreateCommentCommand extends CommandBase
{
    const COLUMNS = [
        'track' => 'track_id',
        'album' => 'album_id',
        'playlist' => 'playlist_id',
        'user' => 'profile_id',
    ];

    private $_input;
    private $_id;
    private $_type;

    public function __construct($type, $id, $input)
    {
        $this->_input = $input;
        $this->_id = $id;
        $this->_type = $type;
    }

    /**
     * @return bool
     */
    public function authorize()
    {
        $user = Auth::user();

        return $user != null && isset(self::COLUMNS[$this->_type])
            && ResourceFinder::findVisible($this->_type, $this->_id, $user) !== null;
    }

    /**
     * @throws \Exception
     * @return CommandResponse
     */
    public function execute()
    {
        $rules = [
            'content' => 'required',
        ];

        $validator = Validator::make($this->_input, $rules);

        if ($validator->fails()) {
            return CommandResponse::fail($validator);
        }

        $comment = new Comment();
        $comment->user_id = Auth::user()->id;
        $comment->content = $this->_input['content'];

        $column = self::COLUMNS[$this->_type];
        $comment->$column = $this->_id;
        $comment->save();

        // Recount the comments on whatever was commented on
        $entity = ResourceFinder::findVisible($this->_type, $this->_id, Auth::user());
        $entity->comment_count = Comment::where($column, $this->_id)->count();
        $entity->save();

        Notification::newComment($comment);

        return CommandResponse::succeed(Comment::mapPublic($comment));
    }
}
