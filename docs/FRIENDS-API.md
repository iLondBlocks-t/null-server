# Friends service API (relay box)

Base URL: http://144.217.64.5:6837 (HTTP; playit free tier has no TCP tunnels, and the host's TCP allocation on the game port is open).

Storage: SQLite /home/container/friends.db. Passwords bcrypt (password_hash), tokens 128-bit random stored as sha256. Rate limits: register/login 10/min/IP, other ops 120/min/token. Body cap 128 KB.

Auth: token returned by register/login; send in the JSON body (POST) or `?token=` (GET).

- POST /acc/register {user,pass} -> {token} | {error:"taken"|"invalid"}; user 3-16 [A-Za-z0-9_], case-insensitive unique
- POST /acc/login {user,pass} -> {token} | {error:"bad_login"}
- POST /acc/skin {token,png_b64} (PNG, max 64x32) -> {ok:true} | {error:"bad_png"|"too_big"}
- GET /skin/get?user=X -> image/png | 404
- POST /presence {token,hosting:0|1,world} every ~15 s; online = seen < 60 s
- POST /friends/add {token,user} -> {ok,accepted} (auto-accepts a reverse pending request)
- POST /friends/accept {token,user}; POST /friends/decline {token,user}
- GET /friends/list?token= -> [{user,online,hosting,world}]
- GET /friends/requests?token= -> [{user}]
- POST /invite/send {token,to} (sender must be hosting; records addr 147.185.221.220:51082 + world + time)
- GET /invite/poll?token= -> fresh (<2 min) unconsumed invites [{from,addr,world,time}], consumed on read
- POST /chat/send {token,to,text<=300}
- GET /chat/poll?token=&after_id=N -> [{id,from,text,time}] (id cursor, messages kept 24 h)

Friends-only guards: invites and chat require an accepted friendship.
Verified end-to-end 2026-12-08 00:47 UTC (register, dup, bad login, presence, add/accept, list with presence, invite send/poll/consume, chat send/poll, skin upload/get, guards).
