package main

import (
	"net/http"

	encore "sdk.encore.dev/v2"
)

func main() {
	encore.Run(http.NewServeMux())
}
