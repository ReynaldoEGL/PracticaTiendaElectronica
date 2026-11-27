FROM golang:1.23-alpine AS build
WORKDIR /src
COPY go.mod main.go ./
RUN go mod tidy && CGO_ENABLED=0 go build -o /inventario .
FROM alpine:3.22
RUN apk add --no-cache curl && mkdir -p /data
COPY --from=build /inventario /inventario
ENV GIN_MODE=release
EXPOSE 8004
CMD ["/inventario"]
