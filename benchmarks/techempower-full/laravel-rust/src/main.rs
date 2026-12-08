use std::process::ExitCode;

use laravel::db;
use laravel::prelude::*;
use laravel::view::Html;
use serde::Serialize;
use tokio::sync::OnceCell;

#[global_allocator]
static GLOBAL: mimalloc::MiMalloc = mimalloc::MiMalloc;

#[derive(Serialize)]
struct Message {
    message: &'static str,
}

#[derive(Serialize, Clone, Copy, db::FromRow)]
struct World {
    id: i32,
    #[serde(rename = "randomNumber")]
    #[db(rename = "randomnumber")]
    random_number: i32,
}

#[derive(db::FromRow)]
struct Fortune {
    id: i32,
    message: String,
}

static WORLD_CACHE: OnceCell<Vec<World>> = OnceCell::const_new();

fn main() -> ExitCode {
    Application::configure()
        .with_routing(|routing, _| {
            routing.routes(routes);
        })
        .run()
}

fn routes(route: &mut Router) {
    route.get("/json", handle_json);
    route.get("/plaintext", handle_plaintext);
    route.get("/db", handle_db);
    route.get("/queries", handle_queries);
    route.get("/fortunes", handle_fortunes);
    route.get("/updates", handle_updates);
    route.get("/cached-queries", handle_cached_queries);
}

async fn handle_json() -> Json<Message> {
    Json(Message {
        message: "Hello, World!",
    })
}

async fn handle_plaintext() -> &'static str {
    "Hello, World!"
}

async fn handle_db() -> laravel::Result<Json<World>> {
    let id = fastrand::i32(1..=10000);
    let world = db::query!("SELECT id, randomnumber FROM world WHERE id = {id}")
        .select_one_as::<World>()
        .await?
        .or_abort(404)?;

    Ok(Json(world))
}

async fn handle_queries(request: Request) -> laravel::Result<Json<Vec<World>>> {
    let count = clamp_query_param(request.uri().query(), "queries");
    let mut worlds = Vec::with_capacity(count);

    for _ in 0..count {
        let id = fastrand::i32(1..=10000);
        let world = db::query!("SELECT id, randomnumber FROM world WHERE id = {id}")
            .select_one_as::<World>()
            .await?
            .or_abort(404)?;
        worlds.push(world);
    }

    Ok(Json(worlds))
}

async fn handle_fortunes() -> laravel::Result<Html> {
    let mut fortunes = db::query!("SELECT id, message FROM fortune")
        .select_as::<Fortune>()
        .await?;

    fortunes.push(Fortune {
        id: 0,
        message: "Additional fortune added at request time.".to_owned(),
    });
    fortunes.sort_by(|a, b| a.message.cmp(&b.message));

    let mut html = String::with_capacity(1024);
    html.push_str(
        "<!DOCTYPE html><html><head><title>Fortunes</title></head><body><table><tr><th>id</th><th>message</th></tr>",
    );
    for fortune in &fortunes {
        use std::fmt::Write;
        let _ = write!(html, "<tr><td>{}</td><td>", fortune.id);
        push_escaped_html(&mut html, &fortune.message);
        html.push_str("</td></tr>");
    }
    html.push_str("</table></body></html>");

    Ok(Html::raw(html))
}

async fn handle_updates(request: Request) -> laravel::Result<Json<Vec<World>>> {
    let count = clamp_query_param(request.uri().query(), "queries");
    let mut worlds = Vec::with_capacity(count);

    for _ in 0..count {
        let id = fastrand::i32(1..=10000);
        let mut world = db::query!("SELECT id, randomnumber FROM world WHERE id = {id}")
            .select_one_as::<World>()
            .await?
            .or_abort(404)?;
        world.random_number = fastrand::i32(1..=10000);
        worlds.push(world);
    }

    let mut sorted = worlds.clone();
    sorted.sort_by_key(|w| w.id);

    db::transaction(async |tx| {
        for world in &sorted {
            let rn = world.random_number;
            let id = world.id;
            db::query!(tx, "UPDATE world SET randomnumber = {rn} WHERE id = {id}")
                .update()
                .await?;
        }
        Ok(())
    })
    .await?;

    Ok(Json(worlds))
}

async fn handle_cached_queries(request: Request) -> laravel::Result<Json<Vec<World>>> {
    let cache = WORLD_CACHE
        .get_or_try_init(|| async {
            let rows = db::query!("SELECT id, randomnumber FROM world")
                .select_as::<World>()
                .await?;
            let mut table = vec![
                World {
                    id: 0,
                    random_number: 0,
                };
                10001
            ];
            for row in rows {
                if (1..=10000).contains(&row.id) {
                    table[row.id as usize] = row;
                }
            }
            Ok::<_, laravel::Error>(table)
        })
        .await?;

    let count = clamp_query_param(request.uri().query(), "count");
    let mut out = Vec::with_capacity(count);
    for _ in 0..count {
        let id = fastrand::usize(1..=10000);
        out.push(cache[id]);
    }

    Ok(Json(out))
}

fn clamp_query_param(query: Option<&str>, key: &str) -> usize {
    let Some(qs) = query else {
        return 1;
    };
    for pair in qs.split('&') {
        if let Some((k, v)) = pair.split_once('=')
            && k == key
        {
            return v.parse::<isize>().map_or(1, |n| n.clamp(1, 500) as usize);
        }
    }
    1
}

fn push_escaped_html(out: &mut String, s: &str) {
    for ch in s.chars() {
        match ch {
            '&' => out.push_str("&amp;"),
            '<' => out.push_str("&lt;"),
            '>' => out.push_str("&gt;"),
            '"' => out.push_str("&quot;"),
            '\'' => out.push_str("&#039;"),
            _ => out.push(ch),
        }
    }
}
