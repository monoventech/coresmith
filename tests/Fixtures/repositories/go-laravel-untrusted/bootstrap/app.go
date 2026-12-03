package bootstrap

import (
	laravel "go.laravel.com"
	"go.laravel.com/config"

	"app/routes"
)

func Options() laravel.Options {
	return laravel.Options{
		Routes: laravel.Routes{
			Web:    routes.Web,
			Health: "/up",
		},
		Middleware: func(m *laravel.Middleware, cfg *config.Config) {
		},
	}
}
